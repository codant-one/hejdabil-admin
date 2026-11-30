<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileRequest;
use App\Http\Requests\UserRequest;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use Spatie\Permission\Middlewares\PermissionMiddleware;
use App\Jobs\SendEmailJob;
use App\Events\ForceLogoutUserEvent;

use App\Models\User;
use App\Models\UserDetails;
use App\Models\UserRegisterToken;
use App\Models\SupplierActivity;
use App\Models\Supplier;

class UsersController extends Controller
{
    public function __construct()
    {
        $this->middleware('jwt');
        $this->middleware(PermissionMiddleware::class . ':view users|administrator')->only(['index']);
        $this->middleware(PermissionMiddleware::class . ':create users|administrator')->only(['store']);
        $this->middleware(PermissionMiddleware::class . ':edit users|administrator')->only(['update','updatePasswordUser']);
        $this->middleware(PermissionMiddleware::class . ':delete users|administrator')->only(['destroy']);
        // Reactivating is offered while creating a user, so either permission allows it
        $this->middleware(PermissionMiddleware::class . ':create users|delete users|administrator')->only(['inactiveUser', 'activate']);
    }

    /**
     * Administrators that were deleted and can be reactivated.
     */
    private function deletedAdministrators()
    {
        return User::onlyTrashed()->whereHas('roles', function ($query) {
            $query->whereIn('name', ['SuperAdmin', 'Administrator']);
        });
    }

    /**
     * Tells the create form whether the email belongs to a deleted administrator.
     */
    public function inactiveUser(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email']
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'feedback' => 'params_validation_failed',
                'message' => $validator->errors()
            ], 400);
        }

        try {

            $user = $this->deletedAdministrators()->where('email', $request->email)->first();

            return response()->json([
                'success' => true,
                'data' => [
                    'inactive_user' => $user?->only(['id', 'email'])
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            
            $limit = $request->has('limit') ? $request->limit : 10;;

            $query = User::with(['roles', 'userDetail'])
                         ->whereHas('roles', function ($query) {
                            $query->where('name', 'SuperAdmin')
                                ->orWhere('name', 'Administrator');
                         })
                         ->applyFilters(
                            $request->only([
                                'search',
                                'orderByField',
                                'orderBy',
                                'role_name'
                            ])
                        );

            $count = $query->count();

            $users = ($limit == -1) ? $query->paginate($query->count()) : $query->paginate($limit);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'users' => $users,
                    'usersTotalCount' => $count
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     *
     * Store a newly created resource in storage.
     */
    public function store(UserRequest $request): JsonResponse
    {
        try{
            
            $user = User::createUser($request);

            UserRegisterToken::updateOrCreate(
                ['user_id' => $user->id],
                ['token' => Str::random(60)]
            );

            $email = $user->email;
            $subject = 'Välkommen till Bilflogg - ditt konto är skapat';
    
            $data = [
                'title' => 'Välkommen till Bilflogg',
                'user' => $user->name . ' ' . $user->last_name,
                'email'=> $email,
                'password' => $request->password,
                'buttonLink' => env('APP_DOMAIN'),
                'icon' => asset('/images/users.png'),
            ];
    
            // Send email asynchronously
            SendEmailJob::dispatch(
                'emails.auth.user_created',
                $data,
                $email,
                $subject
            ); 

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => 'users_admin',
                'action_type' => 'create_user',
                'title' => 'Användare #'.$user->id.' '.$user->name.' '.$user->last_name.' tillagd',
                'description' => 'En ny användare har lagts till.',
                'icon' => 'custom-users',
                'route' => '/dashboard/admin/users/'.$user->id,
                'metadata' => json_encode([
                    'user_id' => $user->id,
                    'new_values' => $request->only([
                        'name', 'last_name', 'email', 'password'
                    ])
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user' => $user
                ]
            ], 200);
        
        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }

    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UserRequest $request, $id): JsonResponse
    {
        try {

            $user = User::with('roles', 'userDetail')->find($id);

            if (!$user)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Användaren hittades inte'
                ], 404);
            
            $oldValues = $user->only(['name', 'last_name', 'email']);
            $oldValues['personal_address'] = $user->userDetail->personal_address ?? null;
            $oldValues['personal_phone'] = $user->userDetail->personal_phone ?? null;

            $user->updateUser($request, $user); 

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => 'users_admin',
                'action_type' => 'update_user',
                'title' => 'Användare #'.$user->id.' '.$user->name.' '.$user->last_name.' uppdaterad',
                'description' => 'En användare har uppdaterats.',
                'icon' => 'custom-users',
                'route' => '/dashboard/admin/users/'.$user->id,
                'metadata' => json_encode([
                    'user_id' => $user->id,
                    'old_values' => $oldValues,
                    'new_values' => $request->only([
                        'name', 'last_name', 'email', 'personal_address', 'personal_phone'
                    ])
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user' => $user
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        try {

            $user = User::with('roles', 'userDetail')->find($id);

            if (!$user)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Användaren hittades inte'
                ], 404);
            
            $oldValues = $user->only(['name', 'last_name', 'email']);
            $oldValues['personal_address'] = $user->userDetail->personal_address ?? null;
            $oldValues['personal_phone'] = $user->userDetail->personal_phone ?? null;

            event(new ForceLogoutUserEvent($user->id));

            $user->deleteUser($id);

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => 'users_admin',
                'action_type' => 'delete_user',
                'title' => 'Användare #'.$user->id.' '.$user->name.' '.$user->last_name.' borttagen',
                'description' => 'En användare har tagits bort.',
                'icon' => 'custom-users',
                'route' => '/dashboard/admin/users/'.$user->id,
                'metadata' => json_encode([
                    'user_id' => $user->id,
                    'old_values' => $oldValues
                ])
            ]);

            SupplierActivity::where('entity_id', $user->id)
                ->where('entity_type', 'users_admin')
                ->update(['route' => null]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user' => $user
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }


    public function activate($id)
    {
        try {

            $user = $this->deletedAdministrators()->where('id', $id)->first();

            if (!$user)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Användaren hittades inte'
                ], 404);

            $user->activateUser($id);

            // Closes the trash entry, otherwise it would show up twice after a new deletion
            SupplierActivity::markDeletionAsRestored(['users_admin'], $user->id);

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => 'users_admin',
                'action_type' => 'activate_user',
                'title' => 'Användare #'.$user->id.' '.$user->name.' '.$user->last_name.' aktiverad',
                'description' => 'En användare har aktiverats.',
                'icon' => 'custom-users',
                'route' => '/dashboard/admin/users/'.$user->id,
                'metadata' => json_encode([
                    'user_id' => $user->id
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user' => $user
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }


    /**
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateProfile(ProfileRequest $request): JsonResponse
    {

        try {

            $user = Auth::user()->load(['userDetail']);
            $user->updateProfile($request, $user);

            if ($request->hasFile('image')) {
                $image = $request->file('image');

                $path = 'avatars/';

                $file_data = uploadFile($image, $path, $user->avatar);

                $user->avatar = $file_data['filePath'];
                $user->update();
            } 

            $userData = getUserData($user->load(['userDetail']));

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => $userData
                ]
            ], 200);


        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $validate = Validator::make($request->all(), [
            'password' => 'required'
        ]);
    
        if ($validate->fails()) {
            return response()->json([
                'success' => false,
                'feedback' => 'params_validation_failed',
                'message' => $validate->errors()
            ], 400);
        }

        try {

            $user = Auth::user()->load(['userDetail']);
            $user->password = Hash::make($request->password);
            $user->save();

            $email = $user->email;
            $subject = 'Ditt lösenord har uppdaterats';
    
            $data = [
                'title' => 'Ditt lösenord har uppdaterats',
                'buttonLink' => env('APP_DOMAIN'),
                'icon' => asset('/images/reset-password.png')
            ];
    
            // Send email asynchronously
            SendEmailJob::dispatch(
                'emails.auth.reset_password',
                $data,
                $email,
                $subject
            ); 

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => 'users_admin',
                'action_type' => 'update_password',
                'title' => 'Lösenord för '.$user->name.' '.$user->last_name.' uppdaterat',
                'description' => 'Användarens lösenord har uppdaterats.',
                'icon' => 'custom-supplier',
                'route' => '/dashboard/admin/users/'.$user->id,
                'metadata' => json_encode([
                    'user_id' => $user->id,
                    'email' => $user->email,
                ])
            ]);


            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => getUserData($user)
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function updatePasswordUser(Request $request, string $id): JsonResponse
    {
        $validate = Validator::make($request->all(), [
            'password' => 'required',
            'type' => 'required'
        ]);

        if ($validate->fails()) {
            return response()->json([
                'success' => false,
                'feedback' => 'params_validation_failed',
                'message' => $validate->errors()
            ], 400);
        }

        try {

            $user = User::with(['userDetail'])->find($id);
        
            if (!$user)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Användaren hittades inte'
                ], 404);

            $user->password = Hash::make($request->password);
            $user->save();

            $entity_type = $request->type === 'suppliers' ? 'suppliers' : ( $request->type === 'users_admin' ? 'users_admin' : 'users');
            $action_type = $request->type === 'suppliers' ? 'password_suppliers' : ( $request->type === 'users_admin' ? 'password_users_admin' : 'password_users');
            $route = $request->type === 'suppliers' ? '/dashboard/admin/suppliers' : ($request->type === 'users_admin' ? '/dashboard/admin/users-admin/' : null);

            SupplierActivity::createActivity([
                'entity_id' => $user->id,
                'entity_type' => $entity_type,
                'action_type' => $action_type,
                'title' => 'Lösenord för '.$user->name.' '.$user->last_name.' uppdaterat',
                'description' => 'Användarens lösenord har uppdaterats.',
                'icon' => 'custom-supplier',
                'route' => $route ? $route . $user->id : null,
                'metadata' => json_encode([
                    'user_id' => $user->id,
                    'email' => $user->email,
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => getUserData($user)
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function getOnline(Request $request): JsonResponse
    {
        try{
            
            $users = User::getOnline($request);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'users' => $users
                ]
            ], 200);
        
        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function getProfile(): JsonResponse
    {

        try {

            $user = User::find(Auth::user()->id);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => $user
                ]
            ], 200);


        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function updateCompany(Request $request): JsonResponse
    {

        try {

            $user = Auth::user()->load(['userDetail']);
            $user_details = UserDetails::where('user_id', $user->id)->first();
            $user_details->updateOrCreateUser($request, $user);

            if ($request->hasFile('logo')) {
                $image = $request->file('logo');

                $path = 'logos/';

                $file_data = uploadFile($image, $path, $user_details->logo);

                $user_details->logo = $file_data['filePath'];
                $user_details->update();
            }

            if($request->hasFile('img_signature')){
                $image = $request->file('img_signature');

                $path = 'img_signatures/';

                $file_data = uploadFile($image, $path, $user_details->img_signature);

                $user_details->img_signature = $file_data['filePath'];
                $user_details->update();
            }
            
            $userData = getUserData($user->load(['userDetail']));

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => $userData
                ]
            ], 200);


        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function updateLogo(Request $request): JsonResponse
    {

        try {

            $user = Auth::user()->load(['userDetail']);
            $user_details = UserDetails::where('user_id', $user->id)->first();

            if ($request->hasFile('logo')) {
                $image = $request->file('logo');

                $path = 'logos/';

                $file_data = uploadFile($image, $path, $user_details->logo);

                $user_details->logo = $file_data['filePath'];
                $user_details->update();
            } else {
                $user_details->logo = null;
                $user_details->update();
            }

            $userData = getUserData($user->load(['userDetail']));

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => $userData
                ]
            ], 200);


        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function updateSignature(Request $request): JsonResponse
    {

        try {

            $user = Auth::user()->load(['userDetail']);
            $user_details = UserDetails::where('user_id', $user->id)->first();

            if ($request->hasFile('img_signature')) {
                $image = $request->file('img_signature');

                $path = 'img_signatures/';

                $file_data = uploadFile($image, $path, $user_details->img_signature);

                $user_details->img_signature = $file_data['filePath'];
                $user_details->update();
            } else {
                $user_details->img_signature = null;
                $user_details->update();
            }

            $userData = getUserData($user->load(['userDetail']));

            return response()->json([
                'success' => true,
                'data' => [ 
                    'user_data' => $userData
                ]
            ], 200);


        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

}
