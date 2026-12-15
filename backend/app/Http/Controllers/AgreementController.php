<?php

namespace App\Http\Controllers;

use App\Http\Requests\AgreementRequest;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

use Spatie\Permission\Middlewares\PermissionMiddleware;
use App\Services\CacheService;
use App\Jobs\SendEmailJob;
use App\Services\TwilioSms;

use App\Models\Agreement;
use App\Models\AgreementType;
use App\Models\Vehicle;
use App\Models\Brand;
use App\Models\CarModel;
use App\Models\CarBody;
use App\Models\Gearbox;
use App\Models\Iva;
use App\Models\Fuel;
use App\Models\State;
use App\Models\Client;
use App\Models\ClientType;
use App\Models\AgreementClient;
use App\Models\VehicleClient;
use App\Models\GuarantyType;
use App\Models\InsuranceType;
use App\Models\Currency;
use App\Models\PaymentType;
use App\Models\Identification;
use App\Models\Advance;
use App\Models\CommissionType;
use App\Models\Supplier;
use App\Models\Commission;
use App\Models\Offer;
use App\Models\SupplierActivity;
use App\Models\User;;
use App\Models\UserDetails;
use App\Models\Config;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Payout;

class AgreementController extends Controller
{
    public function __construct()
    {
        $this->middleware(PermissionMiddleware::class . ':view agreements|administrator')->only(['index']);
        $this->middleware(PermissionMiddleware::class . ':create agreements|administrator')->only(['store', 'linkPayout']);
        $this->middleware(PermissionMiddleware::class . ':edit agreements|administrator')->only(['update']);
        $this->middleware(PermissionMiddleware::class . ':delete agreements|administrator')->only(['destroy']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {

            $limit = $request->has('limit') ? $request->limit : 10;

            $query = Agreement::with([
                        'token' => function($query) {
                            $query->select('tokens.id', 'tokens.agreement_id', 'tokens.signing_token', 'tokens.recipient_email', 'tokens.signature_status', 'tokens.token_expires_at')
                                  ->with(['histories' => function($q) {
                                      $q->select('id', 'token_id', 'event_type', 'description', 'created_at')
                                        ->orderBy('created_at', 'asc');
                                  }]);
                        },
                        'offer:id,offer_id,reg_num,price',
                        'commission:id,commission_id,commission_type_id,commission_fee,selling_price',
                        'commission.vehicle:id,commission_id,reg_num,model_id',
                        'commission.client:id,fullname,email,phone',
                        'agreement_type:id,name',
                        'agreement_client:id,agreement_id,client_id,fullname,email,phone',
                        'agreement_client.client:id,fullname,deleted_at',
                        'vehicle_interchange:id,reg_num,model_id',
                        'vehicle_client:id,vehicle_id,client_id,fullname,email',
                        'vehicle_client.client:id,fullname,deleted_at',
                        'vehicle_client.vehicle:id,reg_num,model_id',
                        'supplier' => function ($q) {
                            $q->select('id', 'user_id', 'boss_id', 'deleted_at')
                              ->withTrashed()
                              ->with(['user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'deleted_at')->withTrashed()]);
                        },
                        'user' => function ($q) {
                                                                $q->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')
                                    ->withTrashed();
                        },
                        'user.userDetail:user_id,avatar_id,logo'
                    ])->applyFilters(
                        $request->only([
                            'search',
                            'orderByField',
                            'orderBy',
                            'supplier_id',
                            'client_id',
                            'status',
                            'agreement_type_id',
                            'date_from',
                            'date_to'
                        ])
                    );

            if ($limit == -1) {
                $allAgreements = $query->get();
                $agreements = new \Illuminate\Pagination\LengthAwarePaginator(
                    $allAgreements,
                    $allAgreements->count(),
                    max($allAgreements->count(), 1),
                    1
                );
            } else {
                $agreements = $query->paginate($limit);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'agreements' => $agreements,
                    'agreementsTotalCount' => $agreements->total(),
                    'suppliers' => CacheService::getActiveSuppliers(),
                    'agreementTypes' => CacheService::getAgreementTypes()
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
    public function store(AgreementRequest $request)
    {
        try {

            return DB::transaction(function () use ($request) {
                $payout = null;
                if ($request->filled('payout_id')) {
                    $user = $request->user();
                    $supplierId = match ($user->getRoleNames()->first()) {
                        'Supplier' => $user->supplier->id,
                        'User' => $user->supplier->boss_id,
                        default => null,
                    };

                    $payout = (int) $request->agreement_type_id === 2
                        ? Payout::where('supplier_id', $supplierId)
                            ->where('payout_state_id', 4)
                            ->lockForUpdate()
                            ->find($request->payout_id)
                        : null;

                    if (!$payout) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Endast en slutförd Swish-betalning kan kopplas till ett inköpsavtal.',
                        ], 422);
                    }

                    if ($payout->purchaseAgreement()->withTrashed()->exists()) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Swish-betalningen har redan ett inköpsavtal.',
                        ], 409);
                    }

                    $request->merge(['supplier_id' => $supplierId]);
                }

                $agreement = Agreement::createAgreement($request);

                if ($payout) {
                    $agreement->payout()->associate($payout);
                    $agreement->save();

                    $vehicle = Vehicle::findOrFail($request->vehicle_id);
                    $vehicle->payout()->associate($payout);
                    $vehicle->save();
                }

                // Create initial token with 'created' status when document is created
                $signingToken = Str::uuid()->toString();
                $token = $agreement->token()->create([
                    'signing_token' => $signingToken,
                    'recipient_email' => null, // Will be set when signature is requested
                    'token_expires_at' => now()->addDays(30),
                    'signature_status' => 'created',
                    'placement_x' => Agreement::coordinates($agreement, 'x'),
                    'placement_y' => Agreement::coordinates($agreement, 'y'),
                    'placement_page' => 1, // Default to page 1
                    'signature_alignment' => 'left',
                ]);

                // Log 'created' event when document is created
                \App\Models\TokenHistory::logEvent(
                    tokenId: $token->id,
                    eventType: \App\Models\TokenHistory::EVENT_CREATED,
                    description: 'Avtal skapat i systemet',
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                    metadata: [
                        'agreement_id' => $agreement->id,
                        'agreement_title' => $agreement->title,
                        'user_id' => $agreement->user_id,
                    ]
                );

                SupplierActivity::createActivity([
                    'entity_id' => $agreement->id,
                    'entity_type' => 'agreements',
                    'action_type' => 'create_agreement',
                    'title' => $this->agreementActivityTitle($agreement, ' - skapat'),
                    'description' => 'Ett nytt avtal har skapats.',
                    'icon' => 'custom-contract',
                    'route' => $this->agreementActivityRoute($agreement->id),
                    'metadata' => json_encode([
                        'agreement_id' => $agreement->id,
                        'new_values' => $this->agreementActivityStoredValues($agreement)
                    ])
                ]);

                return response()->json([
                    'success' => true,
                    'data' => [ 
                        'agreement' => Agreement::find($agreement->id)
                    ]
                ]);
            });

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function linkPayout(Request $request, $id): JsonResponse
    {
        $validated = $request->validate(['payout_id' => ['required', 'integer', 'min:1']]);
        $user = $request->user();
        $supplierId = match ($user->getRoleNames()->first()) {
            'Supplier' => $user->supplier->id,
            'User' => $user->supplier->boss_id,
            default => null,
        };

        return DB::transaction(function () use ($validated, $supplierId, $id) {
            $payout = Payout::where('supplier_id', $supplierId)
                ->where('payout_state_id', 4)
                ->lockForUpdate()
                ->find($validated['payout_id']);
            if (!$payout) {
                return response()->json(['success' => false, 'message' => 'Endast en slutförd Swish-betalning kan kopplas till ett inköpsavtal.'], 422);
            }
            if ($payout->purchaseAgreement()->withTrashed()->exists()) {
                return response()->json(['success' => false, 'message' => 'Swish-betalningen har redan ett inköpsavtal.'], 409);
            }

            $agreement = Agreement::where('supplier_id', $supplierId)
                ->where('agreement_type_id', 2)
                ->lockForUpdate()
                ->find($id);
            if (!$agreement) {
                return response()->json(['success' => false, 'message' => 'Inköpsavtalet hittades inte.'], 404);
            }

            $vehicle = Vehicle::where('supplier_id', $supplierId)
                ->where('state_id', 10)
                ->where('agreement_purchase_id', $agreement->id)
                ->whereKey($agreement->vehicle_client?->vehicle_id)
                ->lockForUpdate()
                ->first();
            if (!$vehicle || strtoupper(trim($vehicle->reg_num)) !== strtoupper(trim((string) $payout->message))) {
                return response()->json(['success' => false, 'message' => 'Betalningen måste avse fordonet i lager som hör till inköpsavtalet.'], 422);
            }
            if ($agreement->payout_id !== null || $vehicle->payout_id !== null) {
                return response()->json(['success' => false, 'message' => 'Avtalet eller fordonet är redan kopplat till en betalning.'], 409);
            }

            $agreement->payout()->associate($payout);
            $agreement->save();
            $vehicle->payout()->associate($payout);
            $vehicle->save();

            SupplierActivity::createActivity([
                'entity_id' => $agreement->id,
                'entity_type' => 'agreements',
                'action_type' => 'update_agreement',
                'title' => 'Inköpsavtal #'.$agreement->agreement_id.' - betalning kopplad',
                'description' => 'En Swish-betalning kopplades till det befintliga inköpsavtalet.',
                'icon' => 'custom-contract',
                'route' => $this->agreementActivityRoute($agreement->id),
                'metadata' => json_encode([
                    'agreement_id' => $agreement->id,
                    'old_values' => ['payout_id' => null],
                    'new_values' => ['payout_id' => $payout->id],
                ]),
            ]);

            return response()->json(['success' => true, 'data' => ['agreement' => $agreement]]);
        });
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        try {

            $agreement = Agreement::with([
                        'agreement_type',
                        'guaranty_type',
                        'insurance_type',
                        'currency',
                        'iva',
                        'offer',
                        'commission.vehicle',
                        'commission.client',
                        'payment_types',
                        'vehicle_interchange.model.brand',
                        'vehicle_interchange.carbody',
                        'vehicle_interchange.iva_purchase',
                        'agreement_client',
                        'vehicle_client.vehicle.model.brand',
                        'vehicle_client.vehicle.fuel',
                        'vehicle_client.vehicle.gearbox',
                        'vehicle_client.vehicle.payment.payment_types',
                        'supplier.user',
                        'token' => function($query) {
                            $query->with(['histories' => function($q) {
                                $q->orderBy('created_at', 'asc');
                            }]);
                        }
                    ])->find($id);

            if (!$agreement)
                return response()->json([
                    'sucess' => false,
                    'feedback' => 'not_found',
                    'message' => 'Avtalet hittades inte'
                ], 404);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'agreement' => $agreement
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
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): JsonResponse
    {
        try {

            $agreement = Agreement::with([
                'agreement_client',
                'vehicle_client'
            ])->find($id);
        
            if (!$agreement)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Avtalet hittades inte'
                ], 404);

            $oldValues = $this->agreementActivityStoredValues($agreement);
            
            return DB::transaction(function () use ($request, $agreement, $oldValues) {
                $agreement->updateAgreement($request, $agreement); 
                $agreement->refresh();
                
                SupplierActivity::createActivity([
                    'entity_id' => $agreement->id,
                    'entity_type' => 'agreements',
                    'action_type' => 'update_agreement',
                    'title' => $this->agreementActivityTitle($agreement, '- uppdaterat'),
                    'description' => 'Ett avtal har uppdaterats.',
                    'icon' => 'custom-contract',
                    'route' => $this->agreementActivityRoute($agreement->id),
                    'metadata' => json_encode([
                        'agreement_id' => $agreement->id,
                        'old_values' => $oldValues,
                        'new_values' => $this->agreementActivityStoredValues($agreement)
                    ])
                ]);

                return response()->json([
                    'success' => true,
                    'data' => [ 
                        'agreement' => $agreement
                    ]
                ], 200);
            });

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
    public function destroy($id)
    {
        try {

            $agreement = Agreement::find($id);
        
            if (!$agreement)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Avtalet hittades inte'
                ], 404);

            $oldValues = $this->agreementActivityStoredValues($agreement);

            SupplierActivity::createActivity([
                'entity_id' => $agreement->id,
                'entity_type' => 'agreements',
                'action_type' => 'delete_agreement',
                'title' => $this->agreementActivityTitle($agreement, ' - borttaget'),
                'description' => 'Avtalet togs bort.',
                'icon' => 'custom-contract',
                'metadata' => json_encode([
                    'agreement_id' => $agreement->id,
                    'old_values' => $oldValues
                ])
            ]);

            SupplierActivity::where('entity_id', $agreement->id)
                ->where('entity_type', 'agreements')
                ->update(['route' => null]);
            
            //Delete notifications related to the vehicle's stock edit page to prevent access to deleted vehicle through notifications
            Notification::deleteNotificationsByRoute('agreements?file_id='.$id);

            $agreement->deleteAgreement($id);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'agreement' => $agreement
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

    public function info(Request $request) {

        try {

            $clients = Client::when(
                Auth::check() && Auth::user()->hasRole('Supplier'), function ($query) {
                    return $query->where('supplier_id', Auth::user()->supplier->id);
                }
            )->when(
                Auth::check() && Auth::user()->hasRole('User'), function ($query) {
                    return $query->where('supplier_id', Auth::user()->supplier->boss_id);
                }
            )->get();

            $agreement_type_id = $request->query('agreement_type_id');

            $agreement_id = $this->agreementInfoMaxValue('agreement_id', $agreement_type_id);
            $commission_id = $this->commissionInfoMaxValue();
            $offer_id = $this->offerInfoMaxValue();

            $user = Auth::user();
            $isSupplier = Auth::check() && $user->hasRole('Supplier');
            $isUser = Auth::check() && $user->hasRole('User');

            $supplier_id = match (true) {
                $isSupplier => $user->supplier?->id,
                $isUser => $user->supplier?->boss_id,
                default => null,
            };

            $vehicles = 
                // client_sale is vehicle_clients type 1 and client_purchase is type 2
                Vehicle::with(['model.brand', 'client_sale', 'client_purchase'])
                       ->where('supplier_id', $supplier_id)
                       // Agreement type 1 only lists vehicles in state 12 without a sale agreement
                       ->when((int) $agreement_type_id === 1, function ($query) {
                           return $query->whereNull('agreement_sale_id');
                       })
                       // Agreement type 2 only lists vehicles in state 10 without a purchase agreement
                       ->when((int) $agreement_type_id === 2, function ($query) {
                           return $query->whereNull('agreement_purchase_id');
                       })
                       ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'brands' => CacheService::getBrands(),
                    'models' => CacheService::getCarModels(),
                    'gearboxes' => CacheService::getGearboxes(),
                    'carbodies'  => CacheService::getCarBodies(),
                    'ivas'  => CacheService::getIvas(),
                    'fuels'  => CacheService::getFuels(),
                    'states'  => CacheService::getStates(),
                    'guarantyTypes'  => CacheService::getGuarantyTypes(),
                    'insuranceTypes'  => CacheService::getInsuranceTypes(),
                    'currencies'  => CacheService::getCurrencies(),
                    'paymentTypes'  => CacheService::getPaymentTypes(),
                    'agreementTypes' => CacheService::getAgreementTypes(),
                    'agreement_id' => $agreement_id,
                    'commission_id' => $commission_id,
                    'offer_id' => $offer_id,
                    'vehicles' => $vehicles,    
                    'clients' => $clients,
                    'client_types' => CacheService::getClientTypes(),
                    'identifications' => CacheService::getIdentifications(),
                    'advances' => CacheService::getAdvances(),
                    'commission_types' => CacheService::getCommissionTypes(),
                    'countries' => CacheService::getCountries()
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

    public function sendMails(Request $request, $id)
    {
        try {

            $agreement = Agreement::with([
                'agreement_client',
                'token',
            ])->find($id);

            if (!$agreement)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Avtalet hittades inte'
                ], 404);

            if($agreement->supplier_id === null) {
                //Admin
                $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
                $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
                $configSignature   = Config::getByKey('signature')    ?? ['value' => '[]'];

                // Extract the "value" supporting array or object
                $getValue = function ($cfg) {
                    if (is_array($cfg)) 
                        return $cfg['value'] ?? '[]';
                    if (is_object($cfg) && isset($cfg->value))
                        return $cfg->value;
                    return '[]';
                };
                
                $companyRaw = $getValue($configCompany);
                $logoRaw    = $getValue($configLogo);
                $signatureRaw    = $getValue($configSignature);

                $decodeSafe = function ($raw) {
                    $decoded = json_decode($raw);

                    if (is_string($decoded))
                        $decoded = json_decode($decoded);
                
                    if (!is_object($decoded)) 
                        $decoded = (object) [];
                
                    return $decoded;
                };
                
                $company = $decodeSafe($companyRaw);
                $logoObj    = $decodeSafe($logoRaw);
                $signatureObj    = $decodeSafe($signatureRaw);
                
                $company->logo = $logoObj->logo ?? null;
                $company->img_signature = $signatureObj->img_signature ?? null;
                $logo = $company->logo ? asset('storage/' . $company->logo) : null;
            } else {
                $user = UserDetails::with(['user'])->where('user_id', $agreement->supplier->user_id)->first();
                $company = $user->user->userDetail;
                $company->email = $user->user->email;
                $company->name = $user->user->name;
                $company->last_name = $user->user->last_name;
                $logo = $user->user->userDetail->logo_url ?? null;
            }

            $data = [
                'company' => $company,
                'logo' => $logo,
                'title' => 'Nytt avtal',
                'icon' => asset('/images/agreements-two.png'),
                'user' => $agreement->agreement_client->fullname,
                'text' => 'Vi hoppas att detta meddelande får dig att må bra. <br> Vänligen notera att vi har genererat en ny avtal i ditt namn med följande uppgifter:',
                'agreement' => $agreement,
                'pdfFile' => asset('storage/'.$agreement->file)
            ];

            if($request->emailDefault === true) {
                $clientEmail = $agreement->agreement_client->email;
                $subject = 'Nytt avtal från ' . $company->company;
                
                $pathToFile = storage_path('app/public/' . $agreement->file);
                $attachments = null;
                if (file_exists($pathToFile)) {
                    $attachments = [[
                        'path' => $pathToFile,
                        'as' => Str::replaceFirst('pdfs/', '', $agreement->file),
                        'mime' => 'application/pdf'
                    ]];
                }
                    
                // Send email asynchronously with attachments
                SendEmailJob::dispatch(
                    'emails.agreements.notifications',
                    $data,
                    $clientEmail,
                    $subject,
                    null,
                    null,
                    $attachments
                );
            }

            foreach($request->emails as $email) {

                $subject = 'Din avtal #'. $agreement->agreement_id . ' är tillgänglig';
                
                $pathToFile = storage_path('app/public/' . $agreement->file);
                $attachments = null;
                if (file_exists($pathToFile)) {
                    $attachments = [[
                        'path' => $pathToFile,
                        'as' => Str::replaceFirst('pdfs/', '', $agreement->file),
                        'mime' => 'application/pdf'
                    ]];
                }
                    
                // Send email asynchronously with attachments
                SendEmailJob::dispatch(
                    'emails.agreements.notifications',
                    $data,
                    $email,
                    $subject,
                    null,
                    null,
                    $attachments
                );
            }

            SupplierActivity::createActivity([
                'entity_id' => $agreement->id,
                'entity_type' => 'agreements',
                'action_type' => 'send_agreement',
                'title' => $this->agreementActivityTitle($agreement, ' - skickat'),
                'description' => 'Avtalet skickades via e-post.',
                'icon' => 'custom-contract',
                'route' => $this->agreementActivityRoute($agreement->id),
                'metadata' => json_encode([
                    'agreement_id' => $agreement->id,
                    'new_values' => 
                        [
                            'emailDefault' => $request->emailDefault,
                            'emails' => $request->emails,
                            'agreement_client_email' => $agreement->agreement_client?->email,
                            'signature_status' => $agreement->token?->signature_status,
                        ]                    
                ])
            ]);

            return response()->json([
                'success' => true
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function sendSms(Request $request, $id, TwilioSms $twilioSms)
    {
        $validator = Validator::make($request->all(), [
            'phoneDefault' => ['nullable', 'boolean'],
            'phones' => ['nullable', 'array'],
            'phones.*' => ['required', 'string', 'regex:/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\s.\/0-9]*$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $agreement = Agreement::with([
                'agreement_type',
                'agreement_client',
                'supplier.user.userDetail',
            ])->find($id);

            if (!$agreement) {
                return response()->json([
                    'success' => false,
                    'message' => 'Avtalet hittades inte.',
                ], 404);
            }

            $phoneNumbers = collect($request->input('phones', []))
                ->filter(fn ($phone) => is_string($phone) && trim($phone) !== '')
                ->map(fn ($phone) => trim($phone));

            if ($request->boolean('phoneDefault') && !empty($agreement->agreement_client?->phone))
                $phoneNumbers->prepend(trim($agreement->agreement_client->phone));

            $phoneNumbers = $phoneNumbers->unique()->values();

            if ($phoneNumbers->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ange minst ett telefonnummer för att skicka SMS.',
                ], 422);
            }

            $message = $this->resolveAgreementSmsMessage($agreement);
            $smsSender = $this->resolveSmsSenderForCurrentUser();
            $failedRecipients = [];
            $sentRecipients = [];

            foreach ($phoneNumbers as $phoneNumber) {
                $result = $twilioSms->sendMessage($phoneNumber, $message, $smsSender, [
                    'supplier_id' => $agreement->supplier_id,
                    'source_type' => 'agreement',
                    'source_id' => $this->agreementSourceId($agreement),
                    'action_type' => 'send_agreement_sms',
                ]);

                if ($result === true) {
                    $sentRecipients[] = $phoneNumber;
                    continue;
                }

                $failedRecipients[] = [
                    'phone' => $phoneNumber,
                    'error' => $result,
                ];
            }

            if (empty($sentRecipients)) {
                return response()->json([
                    'success' => false,
                    'message' => collect($failedRecipients)->map(fn ($item) => $item['phone'].': '.$item['error'])->implode(' | '),
                ], 500);
            }

            SupplierActivity::createActivity([
                'entity_id' => $agreement->id,
                'entity_type' => 'agreements',
                'action_type' => 'send_agreement_sms',
                'title' => $this->agreementActivityTitle($agreement, ' - SMS skickat'),
                'description' => 'Avtalet skickades via SMS.',
                'icon' => 'custom-contract',
                'route' => $this->agreementActivityRoute($agreement->id),
                'metadata' => json_encode([
                    'agreement_id' => $agreement->id,
                    'new_values' =>
                        [
                            'signature_status' => $agreement->token?->signature_status,
                            'phones' => $sentRecipients,
                            'phone_default' => $request->boolean('phoneDefault'),
                            'agreement_client_phone' => $agreement->agreement_client?->phone,
                            'signature_status' => $agreement->token?->signature_status,
                            'failed' => $failedRecipients,
                        ] 
                ])
            ]);

            $messageText = empty($failedRecipients)
                ? 'SMS skickat!'
                : 'SMS skickat till '.count($sentRecipients).' nummer. Vissa mottagare misslyckades.';

            return response()->json([
                'success' => true,
                'message' => $messageText,
                'data' => [
                    'sent' => $sentRecipients,
                    'failed' => $failedRecipients,
                ],
            ]);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => 'server_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    private function agreementInfoMaxValue(string $column, mixed $agreementTypeId = null): int
    {
        $query = $this->agreementInfoQuery()->withTrashed();

        if ($column === 'agreement_id' && $agreementTypeId !== null && $agreementTypeId !== '')
            $query->where('agreement_type_id', $agreementTypeId);

        return (int) ($query->max($column) ?? 0);
    }

    private function agreementInfoQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->agreementInfoSupplierScopedQuery(Agreement::query());
    }

    private function commissionInfoMaxValue(): int
    {
        return (int) ($this->agreementInfoSupplierScopedQuery(Commission::query())->max('commission_id') ?? 0);
    }

    private function offerInfoMaxValue(): int
    {
        return (int) ($this->agreementInfoSupplierScopedQuery(Offer::query())->max('offer_id') ?? 0);
    }

    private function agreementInfoSupplierScopedQuery(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $user = Auth::user();

        if (!$user)
            return $query;

        return match (true) {
            $user->hasRole('Supplier') => $query->where('supplier_id', $user->supplier->id),
            $user->hasRole('User') => $query->where('supplier_id', $user->supplier->boss_id),
            $user->hasRole('SuperAdmin'), $user->hasRole('Administrator') => $query->whereNull('supplier_id'),
            default => $query,
        };
    }

    private function agreementActivityRoute(int $agreementId): string
    {
        return '/dashboard/admin/agreements?file_id='.$agreementId;
    }

    private function resolveAgreementSmsMessage(Agreement $agreement): string
    {
        $companyName = $this->resolveAgreementCompanyName($agreement);

        if ($agreement->supplier_id === null) {
            $agreementConfig = Config::getByKey('agreements') ?? ['value' => '[]'];
            $rawValue = is_array($agreementConfig) ? ($agreementConfig['value'] ?? '[]') : ($agreementConfig->value ?? '[]');
            $decoded = json_decode($rawValue, true);

            if (is_string($decoded))
                $decoded = json_decode($decoded, true);

            $smsMessage = is_array($decoded) ? ($decoded['sms_message'] ?? '') : '';

            return $this->finalizeAgreementSmsMessage($smsMessage, $companyName, $agreement);
        }

        $setting = Setting::with('agreement')->where('supplier_id', $agreement->supplier_id)->first();
        $smsMessage = $setting?->agreement?->sms_message ?? '';

        return $this->finalizeAgreementSmsMessage($smsMessage, $companyName, $agreement);
    }

    private function resolveAgreementCompanyName(Agreement $agreement): string
    {
        if ($agreement->supplier_id === null) {
            $companyConfig = Config::getByKey('company') ?? ['value' => '[]'];
            $rawValue = is_array($companyConfig) ? ($companyConfig['value'] ?? '[]') : ($companyConfig->value ?? '[]');
            $decoded = json_decode($rawValue, true);

            if (is_string($decoded))
                $decoded = json_decode($decoded, true);

            return trim((string) ((is_array($decoded) ? ($decoded['company'] ?? '') : '') ?: 'Bilflogg Sverige AB'));
        }

        return trim((string) ($agreement->supplier?->user?->userDetail?->company ?? 'Bilflogg Sverige AB'));
    }

    private function finalizeAgreementSmsMessage(?string $message, string $companyName, Agreement $agreement): string
    {
        $resolvedCompanyName = trim($companyName) ?: 'Bilflogg Sverige AB';
        $fallbackMessage = 'Du har fått ett avtal från '.$resolvedCompanyName.' för digital signering.';
        $normalizedMessage = trim((string) $message) . ' ' . env('APP_DOMAIN') . '/sign/' . $agreement->token->signing_token;

        if ($normalizedMessage === '')
            return $fallbackMessage;

        return str_replace('{Företagsnamn}', $resolvedCompanyName, $normalizedMessage);
    }

    private function agreementActivityTitle(Agreement $agreement, string $suffix): string
    {
        $typeName = $this->agreementActivityTypeName($agreement);
        $identifier = $this->agreementActivityIdentifier($agreement);

        return trim($typeName.' '.$identifier.' '.$suffix);
    }

    private function agreementActivityTypeName(Agreement $agreement): string
    {
        $agreement->loadMissing('agreement_type');

        return $agreement->agreement_type?->name ?? 'Avtal';
    }

    private function agreementActivityIdentifier(Agreement $agreement): string
    {
        $agreement->loadMissing([
            'offer',
            'commission.vehicle',
            'vehicle_client.vehicle',
        ]);

        return match ((int) $agreement->agreement_type_id) {
            4 => $agreement->offer?->reg_num ?? (string) $agreement->agreement_id,
            3 => $agreement->commission?->vehicle?->reg_num ?? (string) $agreement->agreement_id,
            default => $agreement->vehicle_client?->vehicle?->reg_num ?? (string) $agreement->agreement_id,
        };
    }

    private function agreementSourceId(Agreement $agreement): ?int
    {
        $agreement->loadMissing(['offer', 'commission']);

        return match ((int) $agreement->agreement_type_id) {
            4 => $agreement->offer?->offer_id,
            3 => $agreement->commission?->commission_id,
            default => $agreement->agreement_id,
        };
    }

    private function agreementActivityStoredValues(Agreement $agreement): array
    {
        // Cargamos las relaciones para asegurar que la info esté disponible
        $agreement->loadMissing(['agreement_client', 'vehicle_client.vehicle', 'vehicle_interchange', 'offer', 'commission.vehicle']);

        $agreementValues = $agreement->only([
            'agreement_type_id', 'vehicle_client_id', 'vehicle_interchange_id', 'guaranty_type_id',
            'insurance_type_id', 'currency_id', 'payment_type_id', 'iva_id',
            'offer_id', 'commission_id', 'agreement_id', 'sale_date',
            'residual_debt', 'residual_price', 'fair_value', 'price',
            'iva_sale_amount', 'iva_sale_exclusive', 'iva_purchase_amount', 'iva_purchase_exclusive',
            'discount', 'registration_fee', 'total_sale', 'advance_id',
            'vehicle_payment_id', 'middle_price', 'payment_type', 'payment_received',
            'payment_method_forcash', 'installment_amount', 'installment_contract_upon_delivery', 'guaranty',
            'guaranty_description', 'insurance_company', 'insurance_company_description', 'payment_description',
            'terms_other_conditions', 'terms_other_information'
        ]);

        $clientFields = [
            'client_id', 'client_type_id', 'country_id', 'email', 'fullname',
            'organization_number', 'address', 'street', 'postal_code',
            'phone', 'num_iva', 'landline'
        ];

        $clientValues = $agreement->agreement_client
            ? $agreement->agreement_client->only($clientFields)
            : array_fill_keys($clientFields, null);

        $vehicleFields = [
            'supplier_id', 'reg_num', 'year', 'generation',
            'model_id', 'car_body_id', 'fuel_id', 'gearbox_id',
            'color', 'mileage', 'control_inspection', 'purchase_price',
            'purchase_date', 'iva_purchase_id', 'currency_purchase_id', 'currency_sale_id',
            'state_id', 'number_keys', 'service_book', 'summer_tire',
            'winter_tire', 'last_service', 'last_service_date', 'dist_belt',
            'last_dist_belt', 'last_dist_belt_date', 'comments', 'comment', 'chassis',
            'engine', 'car_name', 'iva_purchase_amount', 'iva_purchase_exclusive',
            'sale_price', 'sale_date', 'iva_sale_id', 'sale_comments',
            'iva_sale_amount', 'iva_sale_exclusive', 'discount', 'registration_fee',
            'total_sale', 'costs', 'purchase_client', 'sale_client'
        ];

        $vehicleSource = $agreement->vehicle_client ? $agreement->vehicle_client->vehicle
            : ($agreement->offer ? $agreement->offer 
            : ($agreement->commission ? $agreement->commission->vehicle : null));

        $vehicleValues = $vehicleSource
            ? $vehicleSource->only($vehicleFields)
            : array_fill_keys($vehicleFields, null);

        $vehicleInterchangeValues = [];

        if ($agreement->vehicle_interchange) {
            foreach ($agreement->vehicle_interchange->only($vehicleFields) as $key => $value) {
                $vehicleInterchangeValues[$key.'_interchange'] = $value;
            }
        }

        $commission = $agreement->commission ? $agreement->commission->toArray() : [];
        $commission['commissionId'] = $commission['commission_id'] ?? null;
        unset($commission['commission_id']);

        return array_merge(
            $agreementValues, 
            $clientValues, 
            $vehicleValues,
            $vehicleInterchangeValues,
            $commission
        );
    }

    public function downloadZip(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'ids' => ['required', 'array', 'min:1'],
                'ids.*' => ['required', 'integer'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $ids = collect($request->input('ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();

            if ($ids->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Inga avtal valdes för nedladdning.',
                ], 422);
            }

            $query = Agreement::query();
            $user = Auth::user();

            // Keep visibility parity with list selection: restrict supplier/user,
            // but do not force admin/superadmin to whereNull('supplier_id').
            if ($user?->hasRole('Supplier'))
                $query->where('supplier_id', $user->supplier->id);
            elseif ($user?->hasRole('User'))
                $query->where('supplier_id', $user->supplier->boss_id);

            $agreements = $query
                ->whereIn('id', $ids)
                ->get(['id', 'file']);

            if ($agreements->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Inga avtal hittades för nedladdning.',
                ], 404);
            }

            $tmpDir = storage_path('app/tmp');
            if (!is_dir($tmpDir))
                mkdir($tmpDir, 0775, true);

            $zipPath = $tmpDir.DIRECTORY_SEPARATOR.'agreements_'.Str::uuid().'.zip';
            $zip = new ZipArchive();

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kunde inte skapa zip-filen.',
                ], 500);
            }

            $addedFiles = 0;
            $usedEntryNames = [];

            foreach ($agreements as $agreement) {
                $relativeFilePath = ltrim((string) ($agreement->file ?? ''), '/');

                if ($relativeFilePath === '')
                    continue;

                $absoluteFilePath = storage_path('app/public/'.$relativeFilePath);

                if (!is_file($absoluteFilePath))
                    continue;

                $entryName = basename($relativeFilePath);

                if (isset($usedEntryNames[$entryName]))
                    $entryName = $agreement->id.'_'.$entryName;

                $usedEntryNames[$entryName] = true;
                $zip->addFile($absoluteFilePath, $entryName);
                $addedFiles++;
            }

            $zip->close();

            if ($addedFiles === 0) {
                if (is_file($zipPath))
                    @unlink($zipPath);

                return response()->json([
                    'success' => false,
                    'message' => 'Inga PDF-filer hittades för valda avtal.',
                ], 404);
            }

            return response()->download($zipPath, 'agreements.zip', [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => 'server_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

}
