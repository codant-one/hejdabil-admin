<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

use Spatie\Permission\Middlewares\PermissionMiddleware;

use App\Services\ActivityMetadataResolver;
use App\Services\CacheService;
use App\Services\TrashService;

use App\Models\SupplierActivity;

class ActivitiesController extends Controller
{
    private const PLAN_GATED_FEATURES = [
        'clients',
        'suppliers',
        'billings',
        'invoices',
        'stock',
        'sold',
        'agreements',
        'signed-documents',
        'payouts',
        'notes',
        'my-team',
    ];

    public function __construct()
    {
        $this->middleware(PermissionMiddleware::class . ':view trash|administrator')->only(['destroy', 'restoreItem', 'emptyTrash']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $activityMetadataResolver = new ActivityMetadataResolver();

            $limit = $request->has('limit') ? $request->limit : 10;
        
            $query = SupplierActivity::with([
                                'user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')->withTrashed(),
                                'user.userDetail:user_id,avatar_id,logo',
                                'supplier' => fn($s) => $s->select('id', 'user_id', 'deleted_at')->withTrashed(),
                                'supplier.user:id,name,last_name,deleted_at'
                            ])
                            ->where(function ($actionQuery) use ($request) {
                                if ($request->has('action')) {
                                    $actionQuery->where('action_type', 'LIKE', '%' . $request->action . '%');
                                    
                                    //Para no mostrar los eventos de la papelera (trash) 
                                    //cuando se filtra por delete, es decir cuando se usa el index en la papelera
                                    if ($request->action === 'delete') {
                                        $actionQuery->where('entity_type', '!=' ,'trash');

                                        // Only keep activities whose referenced record is still soft deleted
                                        $this->trash()->applyTrashedEntityFilter($actionQuery);
                                    }
                                }
                            })
                            ->where(function ($stateQuery) use ($request) {
                                if ($request->has('state_id')) {
                                    $stateQuery->where('state_id', $request->state_id);
                                }
                            })
                            ->applyFilters(
                                $request->only([
                                    'search',
                                    'orderByField',
                                    'orderBy',
                                    'supplier_id',
                                    'user_id',
                                    'module',
                                    'action',
                                    'date_from',
                                    'date_to',
                                ]),
                                $request->action !== 'delete'
                            )
                            ->where(function ($activitiesQuery) {
                                    $activitiesQuery
                                        ->whereRaw("LOWER(action_type) NOT LIKE ?", ['%update%'])
                                    ->orWhereNull('metadata')
                                    ->orWhereRaw('JSON_VALID(metadata) = 0')
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.old_values') IS NULL")
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.new_values') IS NULL")
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.old_values') <> JSON_EXTRACT(metadata, '$.new_values')");
                            });


            if ($request->action === 'delete') {
                $this->applyTrashSupplierScope($query);
            }

            $this->applyPermissionFilters($query);

            if ($limit == -1) {
                $allActivities = $query->get();
                $activities = new \Illuminate\Pagination\LengthAwarePaginator(
                    $allActivities,
                    $allActivities->count(),
                    max($allActivities->count(), 1),
                    1
                );
            } else {
                $activities = $query->paginate($limit);
            }

            $activities->setCollection(
                $activityMetadataResolver->enrichCollection($activities->getCollection())
            );

            // Skip Supplier appended attributes: only the related user name is needed
            $activities->getCollection()->each(fn ($activity) => $activity->supplier?->setAppends([]));

            $supplier_id = null;
            $current_supplier_id = null;

            if(Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier') {
                $supplier_id = Auth::user()->supplier->id;
                $current_supplier_id = Auth::user()->supplier->id;
            } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'User') {
                $supplier_id = Auth::user()->supplier->boss_id;
                $current_supplier_id = Auth::user()->supplier->id;
            }

            if (
                Auth::check()
                && (
                    Auth::user()->getRoleNames()[0] === 'Supplier'
                    || Auth::user()->getRoleNames()[0] === 'User'
                )
            ) {
                $users = CacheService::getActiveUsersSuppliers($supplier_id, $current_supplier_id);
            } else {
                $users = CacheService::getActiveAdministratorUsers();
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'activities' => $activities,
                    'activitiesTotalCount' => $activities->total(),
                    'suppliers' => CacheService::getActiveSuppliers(),
                    'users' => $users
                ]
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): JsonResponse
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        try {

            $activity = SupplierActivity::with([
                                'user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')->withTrashed(),
                                'user.userDetail:user_id,avatar_id,logo'
                            ])->find($id);
        
            if (!$activity || !$this->canManageTrashActivity($activity))
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret hittades inte'
                ], 404);

            $itemToDelete = $this->trash()->findTrashedItem($activity);

            if (!$itemToDelete)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret som skulle tas bort hittades inte i papperskorgen'
                ], 404);

            $blockingTables = $this->trash()->purgeTrashedItem($activity, $itemToDelete);

            if (!empty($blockingTables))
                return response()->json([
                    'success' => false,
                    'feedback' => 'has_dependencies',
                    'message' => 'Registret kan inte tas bort permanent eftersom andra poster fortfarande använder det.',
                    'data' => [
                        'dependencies' => $blockingTables
                    ]
                ], 409);

            $this->trash()->closeEntry($activity);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'activity' => $activity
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
     * Removes every entry of the user's trash, with the same rules as removing them one
     * by one. The filters of the page are not applied.
     */
    public function emptyTrash(): JsonResponse
    {
        try {

            $result = $this->trash()->removeEntries($this->trashEntries());

            return response()->json([
                'success' => true,
                'data' => [
                    'removed' => $result['removed'],
                    'kept' => $result['kept']->count()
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
     * Restore deleted Item
     */
    public function restoreItem($id): JsonResponse
    {
        try {

            $activity = SupplierActivity::find($id);

            if (!$activity || !$this->canManageTrashActivity($activity))
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret hittades inte'
                ], 404);

            $itemToRestore = $this->trash()->findTrashedItem($activity);

            if (!$itemToRestore)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret som skulle återställas hittades inte i papperskorgen'
                ], 404);

            $idToRestore = $activity->entity_id;
            $moduleClass = TrashService::MODULES[$activity->entity_type];

            $itemToRestore->restore();
            $activity->update(['state_id' => 1]);

            $metadata = json_decode($activity->metadata);   
            $title = $metadata->title ?? $activity->title;

            if (method_exists($moduleClass, 'restoreItem')) {
                $moduleClass::restoreItem($idToRestore, $metadata);
            }

            SupplierActivity::createActivity([
                'supplier_id' => $activity->supplier_id,
                'entity_id' => $activity->id,
                'entity_type' => 'trash',
                'action_type' => 'update_trash',
                'title' => $title.' återställt',
                'description' => 'Ett borttaget register har återställts.',
                'icon' => 'custom-waste',
                'route' => null,
                'metadata' => json_encode([
                    'activity_id' => $activity->id,
                    'title' => $title.' återställt',
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'activity' => $activity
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

    private function trash(): TrashService
    {
        return new TrashService();
    }

    /**
     * Every entry the user sees in the trash, without the filters of the page.
     */
    private function trashEntries()
    {
        $query = SupplierActivity::query()
            ->where('action_type', 'LIKE', '%delete%')
            ->where('entity_type', '!=', 'trash')
            ->where('state_id', TrashService::STATE_ACTIVE)
            ->orderByDesc('id');

        $this->applyTrashSupplierScope($query);
        $this->trash()->applyTrashedEntityFilter($query);
        $this->applyPermissionFilters($query);

        return $query->get()->filter(fn ($activity) => $this->canManageTrashActivity($activity));
    }

    /**
     * Restrict trash operations to the same supplier scope as the listing.
     */
    private function canManageTrashActivity(SupplierActivity $activity): bool
    {
        $user = Auth::user();

        $supplierId = $this->getCurrentSupplierId();

        if ($user->hasAnyRole(['Supplier', 'User'])) {
            return $supplierId !== null && (int) $activity->supplier_id === $supplierId;
        }

        return $activity->supplier_id === null;
    }

    private function applyTrashSupplierScope($query): void
    {
        $user = Auth::user();
        $supplierId = $this->getCurrentSupplierId();

        if (!$user || ($user->hasAnyRole(['Supplier', 'User']) && $supplierId === null)) {
            $query->whereRaw('1 = 0');
        } elseif ($supplierId === null) {
            $query->whereNull('supplier_id');
        } else {
            $query->where('supplier_id', $supplierId);
        }
    }

    private function getCurrentSupplierId(): ?int
    {
        $user = Auth::user();
        $role = $user?->getRoleNames()[0] ?? null;

        return match ($role) {
            'Supplier' => $user?->supplier?->id,
            'User' => $user?->supplier?->boss_id,
            default => null,
        };
    }

    private function applyPermissionFilters($query): void
    {
        $user = Auth::user();

        if (!$user) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->hasAnyRole(['SuperAdmin', 'Administrator']) || $user->can('administrator')) {
            return;
        }

        $query->where(function ($permissionQuery) use ($user) {
            $hasVisibilityCondition = false;

            $allowEntityType = function (string $entityType) use ($permissionQuery, &$hasVisibilityCondition) {
                $permissionQuery->orWhere('entity_type', $entityType);
                $hasVisibilityCondition = true;
            };

            if ($this->canViewWithPlan($user, 'agreements'))
                $allowEntityType('agreements');

            if ($this->canViewWithPlan($user, 'billings'))
                $allowEntityType('billings');

            if ($this->canViewWithPlan($user, 'clients'))
                $allowEntityType('clients');
            
            if ($this->canViewWithPlan($user, 'suppliers'))
                $allowEntityType('suppliers');

            if ($this->canViewWithPlan($user, 'my-team'))
                $allowEntityType('users');

            if ($this->canViewWithPlan($user, 'trash'))
                $allowEntityType('trash');

            if ($this->canViewWithPlan($user, 'payouts'))
                $allowEntityType('payouts');

            if ($this->canViewWithPlan($user, 'notes')) {
                $allowEntityType('notes');
                $allowEntityType('comment_notes');
            }

            if ($this->canViewWithPlan($user, 'signed-documents'))
                $allowEntityType('documents');

            if ($this->canViewWithPlan($user, 'sold')) {
                $permissionQuery->orWhere(function ($vehicleQuery) {
                    $vehicleQuery
                        ->where('entity_type', 'vehicles')
                        ->whereRaw("LOWER(COALESCE(action_type, '')) = ?", ['sell_vehicle']);
                });

                $hasVisibilityCondition = true;
            }

            if ($this->canViewWithPlan($user, 'stock')) {
                $permissionQuery->orWhere(function ($vehicleQuery) {
                    $vehicleQuery
                        ->where('entity_type', 'vehicles')
                        ->whereRaw("LOWER(COALESCE(action_type, '')) <> ?", ['sell_vehicle']);
                });

                $hasVisibilityCondition = true;
            }

            if (!$hasVisibilityCondition)
                $permissionQuery->whereRaw('1 = 0');
        });
    }

    private function canViewWithPlan($user, string $subject): bool
    {
        if (!$user->can('view ' . $subject)) {
            return false;
        }

        return $this->hasPlanFeatureAccess($user, $subject);
    }

    private function hasPlanFeatureAccess($user, string $subject): bool
    {
        $role = $user->getRoleNames()[0] ?? null;
        $normalizedSubject = strtolower(trim($subject));

        if (!in_array($normalizedSubject, self::PLAN_GATED_FEATURES, true)) {
            return true;
        }

        if ($role !== 'Supplier' && $role !== 'User') {
            return true;
        }

        $supplierSource = $role === 'User'
            ? $user?->supplier?->boss
            : $user?->supplier;

        if (!$supplierSource?->plan_id) {
            return false;
        }

        if ($normalizedSubject === 'payouts' && $role === 'Supplier' && (int) ($supplierSource?->is_payout ?? 0) !== 1) {
            return false;
        }

        $supplierSource->loadMissing([
            'plan.features:id,name',
            'plan.featurePlans.feature:id,name',
        ]);

        $directFeatures = collect($supplierSource?->plan?->features ?? [])
            ->map(fn ($feature) => strtolower(trim((string) ($feature->name ?? ''))));

        $pivotFeatures = collect($supplierSource?->plan?->featurePlans ?? [])
            ->map(fn ($item) => strtolower(trim((string) ($item?->feature?->name ?? ''))));

        $planFeatures = $directFeatures
            ->merge($pivotFeatures)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($planFeatures)) {
            return false;
        }

        return in_array($normalizedSubject, $planFeatures, true);
    }
}
