<?php

namespace App\Models;

use Illuminate\Support\Facades\Log;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Carbon\Carbon;
use PDF;

use App\Http\Requests\VehicleRequest;

use App\Models\Client;
use App\Models\Vehicle;
use App\Models\VehicleClient;
use App\Models\VehiclePayment;
use App\Models\AgreementClient;
use App\Models\Offer;
use App\Models\Commission;
use App\Models\User;
use App\Models\UserDetails;
use App\Models\Config;
use App\Models\Setting;
use App\Models\SettingColor;
use App\Models\SettingAgreement;

class Agreement extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        // The file is only removed when the record leaves the trash for good
        static::forceDeleted(function (self $agreement) {
            if ($agreement->file) {
                deleteFile($agreement->file);
            }
        });
    }

    /**** Relationship ****/
    public function agreement_type() {
        return $this->belongsTo(AgreementType::class, 'agreement_type_id', 'id');
    }

    public function payout() {
        return $this->belongsTo(Payout::class, 'payout_id', 'id');
    }

    public function guaranty_type(){
        return $this->belongsTo(GuarantyType::class, 'guaranty_type_id', 'id');
    }

    public function insurance_type(){
        return $this->belongsTo(InsuranceType::class, 'insurance_type_id', 'id');
    }

    public function currency(){
        return $this->belongsTo(Currency::class, 'currency_id', 'id');
    }

    public function iva(){
        return $this->belongsTo(Iva::class, 'iva_id', 'id');
    }

    public function payment_types(){
        return $this->belongsTo(PaymentType::class, 'payment_type_id', 'id');
    }

    public function vehicle_interchange(){
        return $this->belongsTo(Vehicle::class, 'vehicle_interchange_id', 'id');
    }

    public function user(){
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
    
    public function supplier() {
        return $this->belongsTo(Supplier::class, 'supplier_id', 'id')->withTrashed();
    }

    public function agreement_client(){
        return $this->hasOne(AgreementClient::class, 'agreement_id', 'id');
    }

    public function vehicle_client(){
        return $this->belongsTo(VehicleClient::class, 'vehicle_client_id', 'id');
    }

    public function offer(){
        return $this->belongsTo(Offer::class, 'offer_id', 'id');
    }

    public function commission(){
        return $this->belongsTo(Commission::class, 'commission_id', 'id');
    }

    public function token(): HasOne {
        return $this->hasOne(Token::class, 'agreement_id', 'id')->latestOfMany('id');
    }

    public function tokens(): HasMany {
        return $this->hasMany(Token::class, 'agreement_id', 'id');
    }

    /**** Scopes ****/
    public function scopeWhereSearch($query, $search) {
        $search = trim((string) $search);

        if ($search === '' || in_array(strtolower($search), ['null', 'undefined'], true)) {
            return $query;
        }

        $query->where(function ($q) use ($search) {
            $q->whereHas('offer', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('reg_num', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('commission.client', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('fullname', 'LIKE', '%' . $search . '%')
                          ->orWhere('organization_number', 'LIKE', '%' . $search . '%')
                          ->orWhere('email', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('agreement_client', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('fullname', 'LIKE', '%' . $search . '%')
                          ->orWhere('organization_number', 'LIKE', '%' . $search . '%')
                          ->orWhere('email', 'LIKE', '%' . $search . '%')
                          ->orWhereHas('client', function ($clientQ) use ($search) {
                              $clientQ->where('fullname', 'LIKE', '%' . $search . '%')
                                      ->orWhere('organization_number', 'LIKE', '%' . $search . '%')
                                      ->orWhere('email', 'LIKE', '%' . $search . '%');
                          });
                });
            })
            ->orWhereHas('vehicle_client', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('fullname', 'LIKE', '%' . $search . '%')
                          ->orWhere('organization_number', 'LIKE', '%' . $search . '%')
                          ->orWhere('email', 'LIKE', '%' . $search . '%')
                          ->orWhereHas('client', function ($clientQ) use ($search) {
                              $clientQ->where('fullname', 'LIKE', '%' . $search . '%')
                                      ->orWhere('organization_number', 'LIKE', '%' . $search . '%')
                                      ->orWhere('email', 'LIKE', '%' . $search . '%');
                          });
                });
            })
            ->orWhereHas('commission.vehicle', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('reg_num', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('vehicle_client.vehicle', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('reg_num', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('vehicle_interchange', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('reg_num', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('agreement_type', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('name', 'LIKE', '%' . $search . '%');
                });
            })
            ->orWhereHas('user', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('name', 'LIKE', '%' . $search . '%')
                         ->orWhere('last_name', 'LIKE', '%' . $search . '%')
                         ->orWhere('email', 'LIKE', '%' . $search . '%')
                         ->orWhereRaw("CONCAT(name, ' ', last_name) LIKE ?", ['%' . $search . '%']);
                });
            })
            ->orWhere('agreement_id', 'LIKE', '%' . $search . '%')
            ->orWhere('installment_amount', 'LIKE', '%' . $search . '%'); 
        });

        return $query;
    }

    public function scopeWhereOrder($query, $orderByField, $orderBy) {
        $query->orderByRaw('(IFNULL('. $orderByField .', id)) '. $orderBy);
    }

    public function scopeApplyFilters($query, array $filters) {
        $filters = collect($filters);

        if ($filters->get('supplier_id') !== null) {
            $query->where('supplier_id', $filters->get('supplier_id'));
        } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier') {
            $query->where('supplier_id', Auth::user()->supplier->id);
        } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'User') {
            $query->where('supplier_id', Auth::user()->supplier->boss_id);
        }

        if ($filters->get('agreement_type_id') !== null) {
            $query->where('agreement_type_id', $filters->get('agreement_type_id'));
        }

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('status') !== null) {
            $query->whereHas('token', function($q) use ($filters) {
                $q->where('signature_status', $filters->get('status'));
            });
        }

        if ($filters->get('client_id') !== null) {
            $query->where(function($q) use ($filters) {
                // Client through commission (Type 3 - Commission)
                /*$q->whereHas('commission.client', function($subQ) use ($filters) {
                    $subQ->where('id', $filters->get('client_id'));
                })*/
                // Client through agreement_client (All types)
                $q->whereHas('agreement_client.client', function($subQ) use ($filters) {
                    $subQ->where('id', $filters->get('client_id'));
                })
                // Client through vehicle_client (Type 1 - Sales, Type 2 - Purchase)
                ->orWhereHas('vehicle_client.client', function($subQ) use ($filters) {
                    $subQ->where('id', $filters->get('client_id'));
                });
            });
        }

        if ($filters->get('date_from') && $filters->get('date_to')) {
            $filter = [
                [Carbon::parse($filters->get('date_from'))->format('Y-m-d').' 00:00:00'],
                [Carbon::parse($filters->get('date_to'))->format('Y-m-d').' 23:59:59']
            ];
            $query->whereBetween('created_at', $filter);
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'order_id';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'asc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function scopePaginateData($query, $limit) {
        if ($limit == 'all') {
            return collect(['data' => $query->get()]);
        }

        return $query->paginate($limit);
    }

    // Every agreement of the vehicle, including those where it is the trade-in
    public function scopeRelatedToVehicle($query, Vehicle $vehicle) {
        $query->where(function ($q) use ($vehicle) {
            $q->where('vehicle_interchange_id', $vehicle->id)
              ->orWhereIn('vehicle_client_id', VehicleClient::query()
                  ->toBase()->select('id')->where('vehicle_id', $vehicle->id))
              ->orWhereIn('vehicle_payment_id', VehiclePayment::query()
                  ->toBase()->select('id')->where('vehicle_id', $vehicle->id))
              ->orWhereIn('id', array_filter([
                  $vehicle->agreement_purchase_id,
                  $vehicle->agreement_sale_id
              ]));
        });
    }

    /**** Public methods ****/
    public static function createAgreement($request) {

        switch ($request->agreement_type_id) {
            case 1:
                $request = self::salesAgreement($request);
                break;
            case 2:
                $request = self::purchaseAgreement($request);
                break;
            case 3:
                $request = self::createCommission($request);
                break;
            case 4:
                $request = self::createOffer($request);
                break;
        }

        $isSupplier = Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier';
        $isUser = Auth::user()->getRoleNames()[0] === 'User';
        $supplier_id = match (true) {
            $isSupplier => Auth::user()->supplier->id,
            $isUser => Auth::user()->supplier->boss_id,
            $request->supplier_id === 'null' => null,
            default => $request->supplier_id,
        };

        $agreement = self::create([
            'user_id' => Auth::user()->id,
            'supplier_id' => $supplier_id,
            'agreement_id' => $request->agreement_id,
            'agreement_type_id' => $request->agreement_type_id,
            'vehicle_client_id' => $request->vehicle_client_id === 'null' ? null : $request->vehicle_client_id,
            'vehicle_interchange_id' => $request->vehicle_interchange_id === 'null' ? null : $request->vehicle_interchange_id,
            'guaranty_type_id' => $request->guaranty_type_id === 'null' ? null : $request->guaranty_type_id,
            'insurance_type_id' => $request->insurance_type_id === 'null' ? null : $request->insurance_type_id,
            'currency_id' => $request->currency_id === 'null' ? null : $request->currency_id,
            'payment_type_id' => $request->payment_type_id === 'null' ? null : $request->payment_type_id,
            'iva_id' => $request->iva_id === 'null' ? null : $request->iva_id,
            'offer_id' => $request->offer_id === 'null' ? null : $request->offer_id,
            'commission_id' => $request->commission_id === 'null' ? null : $request->commission_id,
            'agreement_id' => $request->agreement_id,
            'sale_date' => $request->sale_date === 'null' ? null : $request->sale_date,
            'residual_debt' => $request->residual_debt === 'null' ? null : $request->residual_debt,
            'residual_price' => $request->residual_price === 'null' ? null : $request->residual_price,
            'fair_value' => $request->fair_value === 'null' ? null : $request->fair_value,
            'price' => $request->price === 'null' ? null : $request->price,
            'iva_sale_amount' => $request->iva_sale_amount === 'null' ? null : $request->iva_sale_amount,
            'iva_sale_exclusive' => $request->iva_sale_exclusive === 'null' ? null : $request->iva_sale_exclusive,
            'iva_purchase_amount' => $request->iva_purchase_amount === 'null' ? null : $request->iva_purchase_amount,
            'iva_purchase_exclusive' => $request->iva_purchase_exclusive === 'null' ? null : $request->iva_purchase_exclusive,
            'discount' => $request->discount === 'null' ? null : $request->discount,
            'registration_fee' => $request->registration_fee === 'null' ? null : $request->registration_fee,
            'total_sale' => $request->total_sale === 'null' ? null : $request->total_sale,
            'advance_id' => $request->advance_id === 'null' ? null : $request->advance_id,
            'vehicle_payment_id' => $request->vehicle_payment_id === 'null' ? null : $request->vehicle_payment_id,
            'middle_price' => $request->middle_price === 'null' ? null : $request->middle_price,
            'payment_type' => $request->payment_type === 'null' ? null : $request->payment_type,
            'payment_received' => $request->payment_received === 'null' ? null : $request->payment_received,
            'payment_method_forcash' => $request->payment_method_forcash === 'null' ? null : $request->payment_method_forcash,
            'installment_amount' => $request->installment_amount === 'null' ? null : $request->installment_amount,
            'installment_contract_upon_delivery' => $request->installment_contract_upon_delivery === 'null' ? null : $request->installment_contract_upon_delivery,
            'guaranty' => $request->guaranty === 'null' ? null : $request->guaranty,
            'guaranty_description' => $request->guaranty_description === 'null' ? null : $request->guaranty_description,
            'insurance_company' => $request->insurance_company === 'null' ? null : $request->insurance_company,
            'insurance_company_description' => $request->insurance_company_description === 'null' ? null : $request->insurance_company_description,
            'payment_description' => $request->payment_description === 'null' ? null : $request->payment_description,
            'terms_other_conditions' => $request->terms_other_conditions === 'null' ? null : $request->terms_other_conditions,
            'terms_other_information' => $request->terms_other_information === 'null' ? null : $request->terms_other_information
        ]);

        self::linkVehicle($agreement);
        self::clearSaleFieldsOnPurchase($agreement);

        //set agreement ID
        $request->request->add([
            'agreement_id' => $agreement->id
        ]);
        
        AgreementClient::createClient($request);
        
        self::generatePdf($agreement, $request);

        return $agreement;
    }

    public static function updateAgreement($request, $agreement) {

        $previousVehicleId = self::moveToSelectedVehicle($request, $agreement);

        switch ($request->agreement_type_id) {
            case 1:
                self::updateSales($request, $agreement);
                break;
            case 2:
                self::updatePurchase($request, $agreement);
                break;
            case 3:
                self::updateCommission($request, $agreement);
                break;
            case 4:
                self::updateOffer($request, $agreement);
                break;
        }

        $agreement->update([
            'vehicle_client_id' => $request->vehicle_client_id === 'null' ? null : $request->vehicle_client_id,
            'vehicle_interchange_id' => $request->vehicle_interchange_id === 'null' ? null : $request->vehicle_interchange_id,
            'guaranty_type_id' => $request->guaranty_type_id === 'null' ? null : $request->guaranty_type_id,
            'insurance_type_id' => $request->insurance_type_id === 'null' ? null : $request->insurance_type_id,
            'currency_id' => $request->currency_id === 'null' ? null : $request->currency_id,
            'payment_type_id' => $request->payment_type_id === 'null' ? null : $request->payment_type_id,
            'iva_id' => $request->iva_id === 'null' ? null : $request->iva_id,
            'offer_id' => $request->offer_id === 'null' ? null : $request->offer_id,
            'commission_id' => $request->commission_id === 'null' ? null : $request->commission_id,
            'agreement_id' => $request->agreement_id,
            'sale_date' => $request->sale_date === 'null' ? null : $request->sale_date,
            'residual_debt' => $request->residual_debt === 'null' ? null : $request->residual_debt,
            'residual_price' => $request->residual_price === 'null' ? null : $request->residual_price,
            'fair_value' => $request->fair_value === 'null' ? null : $request->fair_value,
            'price' => $request->price === 'null' ? null : $request->price,
            'iva_sale_amount' => $request->iva_sale_amount === 'null' ? null : $request->iva_sale_amount,
            'iva_sale_exclusive' => $request->iva_sale_exclusive === 'null' ? null : $request->iva_sale_exclusive,
            'iva_purchase_amount' => $request->iva_purchase_amount === 'null' ? null : $request->iva_purchase_amount,
            'iva_purchase_exclusive' => $request->iva_purchase_exclusive === 'null' ? null : $request->iva_purchase_exclusive,
            'discount' => $request->discount === 'null' ? null : $request->discount,
            'registration_fee' => $request->registration_fee === 'null' ? null : $request->registration_fee,
            'total_sale' => $request->total_sale === 'null' ? null : $request->total_sale,
            'advance_id' => $request->advance_id === 'null' ? null : $request->advance_id,
            'vehicle_payment_id' => $request->vehicle_payment_id === 'null' ? null : $request->vehicle_payment_id,
            'middle_price' => $request->middle_price === 'null' ? null : $request->middle_price,
            'payment_type' => $request->payment_type === 'null' ? null : $request->payment_type,
            'payment_received' => $request->payment_received === 'null' ? null : $request->payment_received,
            'payment_method_forcash' => $request->payment_method_forcash === 'null' ? null : $request->payment_method_forcash,
            'installment_amount' => $request->installment_amount === 'null' ? null : $request->installment_amount,
            'installment_contract_upon_delivery' => $request->installment_contract_upon_delivery === 'null' ? null : $request->installment_contract_upon_delivery,
            'guaranty' => $request->guaranty === 'null' ? null : $request->guaranty,
            'guaranty_description' => $request->guaranty_description === 'null' ? null : $request->guaranty_description,
            'insurance_company' => $request->insurance_company === 'null' ? null : $request->insurance_company,
            'insurance_company_description' => $request->insurance_company_description === 'null' ? null : $request->insurance_company_description,
            'payment_description' => $request->payment_description === 'null' ? null : $request->payment_description,
            'terms_other_conditions' => $request->terms_other_conditions === 'null' ? null : $request->terms_other_conditions,
            'terms_other_information' => $request->terms_other_information === 'null' ? null : $request->terms_other_information
        ]);

        self::linkVehicle($agreement);
        self::clearSaleFieldsOnPurchase($agreement);

        if ($previousVehicleId) {
            self::releasePreviousVehicle($previousVehicleId, $agreement);
        }

        self::generatePdf($agreement, $request);

        return $agreement;
    }

    /**
     * When another existing vehicle is selected while editing a sales or purchase agreement,
     * prepares the request so the agreement is saved on that vehicle, like on create.
     * Returns the id of the previous vehicle, or null when the vehicle doesn't change.
     */
    private static function moveToSelectedVehicle($request, $agreement) {
        $type = (int) $agreement->agreement_type_id;
        $selectedId = (int) $request->vehicle_id;

        if (!in_array($type, [1, 2], true) || !$selectedId) {
            return null;
        }

        $currentId = (int) VehicleClient::whereKey($request->vehicle_client_id)->value('vehicle_id');

        if (!$currentId || $selectedId === $currentId) {
            return null;
        }

        $vehicle = Vehicle::find($selectedId);

        // A different plate means the user is typing a new one, not using the selected vehicle
        if (!$vehicle || strcasecmp((string) $vehicle->reg_num, (string) $request->reg_num) !== 0) {
            return null;
        }

        $column = $type === 1 ? 'agreement_sale_id' : 'agreement_purchase_id';

        if ($vehicle->supplier_id != $agreement->supplier_id || $vehicle->{$column} !== null) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'feedback' => 'params_validation_failed',
                'message' => 'Det valda fordonet kan inte kopplas till detta avtal.'
            ], 400));
        }

        // vehicle_clients type 1 is the buyer and type 2 the seller. updateSales/updatePurchase fill it
        $clientType = $type === 1 ? 1 : 2;
        $vehicleClient = VehicleClient::where('vehicle_id', $vehicle->id)->where('type', $clientType)->first()
            ?? VehicleClient::create(['vehicle_id' => $vehicle->id, 'type' => $clientType]);

        $request->merge(['vehicle_client_id' => $vehicleClient->id]);

        if ($type === 1) {
            $vehicle->update(['state_id' => 12]);
        } else {
            $request->merge(['state_id' => $vehicle->state_id]);

            if (!VehiclePayment::where('vehicle_id', $vehicle->id)->exists()) {
                $request->merge(['vehicle_id' => $vehicle->id]);
                VehiclePayment::createVehiclePayment($request);
            }
        }

        return $currentId;
    }

    /**
     * Unlinks the vehicle that no longer belongs to the agreement. A vehicle left without
     * any sales agreement goes back to stock, the same as cancelling its sale.
     */
    private static function releasePreviousVehicle($vehicleId, $agreement) {
        $vehicle = Vehicle::find($vehicleId);

        if (!$vehicle) {
            return;
        }

        $type = (int) $agreement->agreement_type_id;
        $column = $type === 1 ? 'agreement_sale_id' : 'agreement_purchase_id';

        $remainingId = self::where('agreement_type_id', $type)
            ->whereHas('vehicle_client', fn ($query) => $query->where('vehicle_id', $vehicleId))
            ->latest('id')
            ->value('id');

        Vehicle::whereKey($vehicleId)->update([$column => $remainingId]);

        if ($type === 1 && !$remainingId) {
            Vehicle::cancelVehicle($vehicle->fresh());
        }
    }

    /**
     * The purchase forms send the vehicle's sale data only so the vehicle keeps it,
     * it must not be stored on the purchase agreement.
     */
    private static function clearSaleFieldsOnPurchase($agreement) {
        if ((int) $agreement->agreement_type_id !== 2) {
            return;
        }

        $agreement->update([
            'sale_date' => null,
            'iva_sale_amount' => null,
            'iva_sale_exclusive' => null,
            'discount' => null,
            'total_sale' => null
        ]);
    }

    // The purchase registration fee must not replace the one of the previous sale
    private static function restoreSaleRegistrationFee($vehicleId, $registrationFee) {
        Vehicle::whereKey($vehicleId)->update(['registration_fee' => $registrationFee]);
    }

    /**
     * Stores the agreement id on its vehicle. Only sales (1) and purchase (2)
     * agreements are linked, through the vehicle_client relation.
     */
    public static function linkVehicle($agreement) {
        $column = match ((int) $agreement->agreement_type_id) {
            1 => 'agreement_sale_id',
            2 => 'agreement_purchase_id',
            default => null,
        };

        if ($column === null || !$agreement->vehicle_client_id) {
            return;
        }

        $vehicleId = VehicleClient::whereKey($agreement->vehicle_client_id)->value('vehicle_id');

        if ($vehicleId) {
            Vehicle::whereKey($vehicleId)->update([$column => $agreement->id]);
        }
    }

    public static function deleteAgreement($id) {
        self::deleteAgreements(array($id));
    }

    public static function deleteAgreements($ids) {
        foreach ($ids as $id) {
            $agreement = self::find($id);
            $agreement->delete();
        }
    }

    public static function generatePdf($agreement, $request) {

        $agreement = Agreement::with([
            'agreement_type',
            'guaranty_type',
            'insurance_type',
            'currency',
            'iva',
            'offer',
            'commission.vehicle.carbody',
            'payment_types',
            'vehicle_interchange.model.brand',
            'vehicle_interchange.carbody',
            'vehicle_interchange.iva_purchase',
            'agreement_client',
            'vehicle_client.vehicle.model.brand',
            'vehicle_client.vehicle.fuel',
            'vehicle_client.vehicle.gearbox',
            'vehicle_client.vehicle.payment.payment_types',
            'supplier.user'
        ])->find($agreement->id);

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755,true);
        } //create a folder

        if($agreement->supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            $configSignature   = Config::getByKey('signature')    ?? ['value' => '[]'];
            $configColor   = Config::getByKey('color')    ?? ['value' => '[]'];
            $configAgreements = Config::getByKey('agreements')    ?? ['value' => '[]'];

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
            $colorRaw   = $getValue($configColor);
            $agreementsRaw   = $getValue($configAgreements);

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
            $colorObj   = $decodeSafe($colorRaw);
            $agreementsObj   = $decodeSafe($agreementsRaw);

            $company->logo = $logoObj->logo ?? null;
            $company->img_signature = $signatureObj->img_signature ?? null;
            $logo = $company->logo ? asset('storage/' . $company->logo) : null;
            $company->type = $agreementsObj->type ?? 1;

            $colorSettingId = $colorObj->setting_color_id ?? null;
            $company->theme = $colorObj->theme ?? 0;

            if($colorSettingId) {//existe un id de color
                $color = SettingColor::find($colorSettingId);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $colorObj->primary_color ?? '#29ABE2';
                $company->secondary_color = $colorObj->secondary_color ?? '#E3F4FB';
            }
        } else {
            $user = UserDetails::with(['user'])->where('user_id', $agreement->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;

            $setting = Setting::where('supplier_id', $agreement->supplier_id)->first();
            $company->theme = $setting->theme ?? 0;

            if($setting && $setting->setting_color_id) {//existe un id de color
                $color = SettingColor::find($setting->setting_color_id);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $setting->primary_color ?? '#29ABE2';
                $company->secondary_color = $setting->secondary_color ?? '#E3F4FB';
            }

            if($setting && $setting->setting_agreement_id) {//existe un id de agreement
                $agreementSetting = SettingAgreement::find($setting->setting_agreement_id);

                $company->type = $agreementSetting ? $agreementSetting->type : 1;
            } else {
                $company->type = 1; // Default type if not set
            }
        }

        switch ($request->agreement_type_id) {
            case 1:
                switch ($company->type) {
                    case 1:
                        PDF::loadView('pdfs.sales.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    case 2:
                        PDF::loadView('pdfs.sales.modern', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    case 3:
                        PDF::loadView('pdfs.sales.compact', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    default:
                        PDF::loadView('pdfs.sales.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                }

                //PDF::loadView('pdfs.sales', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                $agreement->file = 'pdfs/'.'försäljningsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf';
                break;
            case 2:
                switch ($company->type) {
                    case 1:
                        PDF::loadView('pdfs.purchases.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    case 2:
                        PDF::loadView('pdfs.purchases.modern', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    case 3:
                        PDF::loadView('pdfs.purchases.compact', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                        break;
                    default:
                        PDF::loadView('pdfs.purchases.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                }

                //PDF::loadView('pdfs.purchase', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf');
                $agreement->file = 'pdfs/'.'inköpsavtal-'.$agreement->vehicle_client->vehicle->reg_num.'-'.$agreement->agreement_id.'.pdf';
                break;
            case 3:
                switch ($company->type) {
                    case 1:
                        PDF::loadView('pdfs.mediation.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf');
                        break;
                    case 2:
                        PDF::loadView('pdfs.mediation.modern', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf');
                        break;
                    case 3:
                        PDF::loadView('pdfs.mediation.compact', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf');
                        break;
                    default:
                        PDF::loadView('pdfs.mediation.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf');
                }

                //PDF::loadView('pdfs.mediation', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf');
                $agreement->file = 'pdfs/'.'förmedlingsavtal-'.$agreement->commission->vehicle->reg_num.'-'.$agreement->commission_id.'.pdf';
                break;
            case 4:
                switch ($company->type) {
                    case 1:
                        PDF::loadView('pdfs.business.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf');
                        break;
                    case 2:
                        PDF::loadView('pdfs.business.modern', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf');
                        break;
                    case 3:
                        PDF::loadView('pdfs.business.compact', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf');
                        break;
                    default:
                        PDF::loadView('pdfs.business.classic', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf');
                }

                //PDF::loadView('pdfs.business', compact('company', 'agreement'))->save(storage_path('app/public/pdfs').'/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf');
                $agreement->file = 'pdfs/'.'prisförslag-'.$agreement->offer->reg_num.'-'.$agreement->offer->offer_id.'.pdf';
                break;
        }

        $agreement->update();
    }

    // agremment types
    public static function salesAgreement($request) {

        if ($request->vehicle_id === 'null') {//no existe

            $vehicleRequest = VehicleRequest::createFrom($request);

            $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());

            if($validate->fails()) {
                $vehicleRequest->failedValidation($validate);
            }

            //Set Vehicle State ID on Sold
            $vehicleRequest->request->add(['state_id' => 12]);
            $vehicleRequest->request->add(['iva_sale_id' => $request->iva_id ]);            

            $vehicle = Vehicle::createVehicle($vehicleRequest);
            $vehicle = Vehicle::updateVehicle($vehicleRequest, $vehicle);

            if ($request->has("vehicle_id"))
                $request->merge([
                    "vehicle_id" => $vehicle->id
                ]);
            else
                $request->request->add([
                    'vehicle_id' => $vehicle->id
                ]);

            if($request->save_client === 'true') {//guarda cliente si no existe vehiculo
                $request->supplier_id = 'null';
                $client = Client::createClient($request);
                $order_id = Client::where('supplier_id', $client->supplier_id)
                                ->withTrashed()
                                ->latest('order_id')
                                ->first()
                                ->order_id ?? 0;

                $client->order_id = $order_id + 1;
                $client->update();
            }

            if ($request->has("client_id"))
                $request->merge([
                    "client_id" => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
                ]);
            else
                $request->request->add([
                    'client_id' => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
                ]);

            VehicleClient::createClient($request);
        } else {// existe pero no esta vendido, aqui agrega el cliente con save_client en caso de 
            $request->request->add(['iva_sale_id' => $request->iva_id ]); 
            $vehicle = Vehicle::find($request->vehicle_id);
            Vehicle::sendVehicle($request, $vehicle); 
        }
        
        $vehicle = Vehicle::with(['client_sale'])->find($vehicle->id);

        //Set VehicleClient ID
       if ($request->has("client_id"))
            $request->merge([
                "vehicle_client_id" => $vehicle->client_sale->id
            ]);
        else
            $request->request->add([
                'vehicle_client_id' => $vehicle->client_sale->id
            ]);

        if ($request->has("interchange") && $request->interchange === 'true') {
            $request->merge(['reg_num' => $request->reg_num_interchange ]);
            $request->merge(['brand_id' => $request->brand_id_interchange ]);
            $request->merge(['brand' => $request->brand_interchange ]);
            $request->merge(['model_id' => $request->model_id_interchange ]);
            $request->merge(['model' => $request->model_interchange ]);
            $request->merge(['car_body_id' => $request->car_body_id_interchange ]);
            $request->merge(['iva_purchase_id' => $request->iva_purchase_id_interchange ]);
            $request->merge(['year' => $request->year_interchange ]);
            $request->merge(['color' => $request->color_interchange ]);
            $request->merge(['purchase_price' => $request->purchase_price_interchange ]);
            $request->merge(['purchase_date' => $request->purchase_date_interchange ]);
            $request->merge(['chassis' => $request->chassis_interchange ]);
            $request->merge(['car_name' => $request->car_name_interchange ]);
            $request->merge(['engine' => $request->engine_interchange ]);
            $request->merge(['mileage' => $request->mileage_interchange ]);
            $request->merge(['generation' => $request->generation_interchange ]);
            $request->merge(['control_inspection' => $request->control_inspection_interchange ]);
            $request->merge(['fuel_id' => $request->fuel_id_interchange ]);
            $request->merge(['gearbox_id' => $request->gearbox_id_interchange ]);
            $request->merge(['number_keys' => $request->number_keys_interchange ]);
            $request->merge(['service_book' => $request->service_book_interchange ]);
            $request->merge(['summer_tire' => $request->summer_tire_interchange ]);
            $request->merge(['winter_tire' => $request->winter_tire_interchange ]);
            $request->merge(['dist_belt' => $request->dist_belt_interchange ]);
            $request->merge(['last_dist_belt' => $request->last_dist_belt_interchange ]);
            $request->merge(['last_dist_belt_date' => $request->last_dist_belt_date_interchange ]);
            $request->merge(['last_service' => $request->last_service_interchange ]);
            $request->merge(['last_service_date' => $request->last_service_date_interchange ]);
            $request->merge(['comments' => $request->comments_interchange ]);
            $request->merge(['sale_date' => null ]);           
            $request->merge(['iva_sale_amount' => null ]);
            $request->merge(['iva_sale_exclusive' => null ]);
            $request->merge(['total_sale' => null ]);

            //Create Vehicle Interchange
            $vehicleRequest = VehicleRequest::createFrom($request);

            $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());
            if($validate->fails()){
                $vehicleRequest->failedValidation($validate);
            }

            //Set Vehicle State ID on InStock
            $vehicleRequest->request->add(['state_id' => 10]);
            $vehicleRequest->request->add(['type' => '2']);//purchase

            $vehicleInterchange = Vehicle::createVehicle($vehicleRequest);
            $vehicleInterchange = Vehicle::updateVehicle($vehicleRequest, $vehicleInterchange);

            if ($request->has("vehicle_interchange_id"))
                $request->merge([
                    "vehicle_interchange_id" => $vehicleInterchange->id
                ]);
            else
                $request->request->add([
                    'vehicle_interchange_id' => $vehicleInterchange->id
                ]);
        }

        return $request;

    }

    public static function updateSales($request, $agreement) {
        //Update Vehicle Client.
        $vehicleClient = VehicleClient::find($request->vehicle_client_id);
        $vehicleClient->updateClient($request, $vehicleClient);
        
        //Update Vehicle.
        $vehicle = Vehicle::find($vehicleClient->vehicle_id);
        $request->request->add(['vehicle_id' => $vehicleClient->vehicle_id]);
        $request->request->add(['state_id' => $vehicle->state_id]);
        $request->request->add(['iva_sale_id' => $request->iva_id]);
        
        $vehicleRequest = VehicleRequest::createFrom($request);

        $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());
        if($validate->fails()){
            $vehicleRequest->failedValidation($validate);
        }

        $vehicle->updateVehicle($vehicleRequest, $vehicle);

        //Update Vehicle interchange.
        if ($request->has("interchange") && $request->interchange === 'true') {
            $request->merge(['reg_num' => $request->reg_num_interchange ]);
            $request->merge(['brand_id' => $request->brand_id_interchange ]);
            $request->merge(['brand' => $request->brand_interchange ]);
            $request->merge(['model_id' => $request->model_id_interchange ]);
            $request->merge(['model' => $request->model_interchange ]);
            $request->merge(['car_body_id' => $request->car_body_id_interchange ]);
            $request->merge(['iva_purchase_id' => $request->iva_purchase_id_interchange ]);
            $request->merge(['year' => $request->year_interchange ]);
            $request->merge(['color' => $request->color_interchange ]);
            $request->merge(['purchase_price' => $request->purchase_price_interchange ]);
            $request->merge(['purchase_date' => $request->purchase_date_interchange ]);
            $request->merge(['chassis' => $request->chassis_interchange ]);
            $request->merge(['car_name' => $request->car_name_interchange ]);
            $request->merge(['engine' => $request->engine_interchange ]);
            $request->merge(['mileage' => $request->mileage_interchange ]);
            $request->merge(['generation' => $request->generation_interchange ]);
            $request->merge(['control_inspection' => $request->control_inspection_interchange ]);
            $request->merge(['fuel_id' => $request->fuel_id_interchange ]);
            $request->merge(['gearbox_id' => $request->gearbox_id_interchange ]);
            $request->merge(['number_keys' => $request->number_keys_interchange ]);
            $request->merge(['service_book' => $request->service_book_interchange ]);
            $request->merge(['summer_tire' => $request->summer_tire_interchange ]);
            $request->merge(['winter_tire' => $request->winter_tire_interchange ]);
            $request->merge(['dist_belt' => $request->dist_belt_interchange ]);
            $request->merge(['last_dist_belt' => $request->last_dist_belt_interchange ]);
            $request->merge(['last_dist_belt_date' => $request->last_dist_belt_date_interchange ]);
            $request->merge(['last_service' => $request->last_service_interchange ]);
            $request->merge(['last_service_date' => $request->last_service_date_interchange ]);
            $request->merge(['comments' => $request->comments_interchange ]);
            $request->merge(['sale_date' => null ]);           
            $request->merge(['iva_sale_amount' => null ]);
            $request->merge(['iva_sale_exclusive' => null ]);
            $request->merge(['total_sale' => null ]);

            // Verificar si vehicle_interchange_id existe y no es null
            if ($request->vehicle_interchange_id !== null && $request->vehicle_interchange_id !== 'null') {
                // Buscar y actualizar vehículo existente
                $vehicleInterchange = Vehicle::find($request->vehicle_interchange_id);
                
                if ($vehicleInterchange) {
                    $request->request->add(['state_id' => $vehicleInterchange->state_id]);
                    $request->request->add(['vehicle_id' => $request->vehicle_interchange_id]);
                    $vehicleRequest = VehicleRequest::createFrom($request);

                    $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());
                    if($validate->fails()){
                        $vehicleRequest->failedValidation($validate);
                    }

                    $vehicleInterchange->updateVehicle($vehicleRequest, $vehicleInterchange);
                }
            } else {
                // Crear nuevo vehículo interchange
                $vehicleRequest = VehicleRequest::createFrom($request);

                $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());
                if($validate->fails()){
                    $vehicleRequest->failedValidation($validate);
                }

                //Set Vehicle State ID on InStock
                $vehicleRequest->request->add(['state_id' => 10]);
                $vehicleRequest->request->add(['type' => '2']);

                $vehicleInterchange = Vehicle::createVehicle($vehicleRequest);
                $vehicleInterchange = Vehicle::updateVehicle($vehicleRequest, $vehicleInterchange);

                if ($request->has("vehicle_interchange_id"))
                    $request->merge([
                        "vehicle_interchange_id" => $vehicleInterchange->id
                    ]);
                else
                    $request->request->add([
                        'vehicle_interchange_id' => $vehicleInterchange->id
                    ]);
            }
        }

        //Update Agreement Client.
        $agreementClient = AgreementClient::where('agreement_id', $agreement->id)->first();
        $agreementClient->updateClient($request, $agreementClient);
    }

    public static function purchaseAgreement($request) {

        if($request->save_client === 'true') {
            $request->supplier_id = 'null';
            $client = Client::createClient($request);
            $order_id = Client::where('supplier_id', $client->supplier_id)
                            ->withTrashed()
                            ->latest('order_id')
                            ->first()
                            ->order_id ?? 0;

            $client->order_id = $order_id + 1;
            $client->update();
        }

        if ($request->has("client_id"))
            $request->merge([
                "client_id" => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
            ]);
        else
            $request->request->add([
                'client_id' => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
            ]);

        if ($request->has("type"))
            $request->merge([
                "type" => '2'
            ]);
        else
            $request->request->add([
                'type' => '2'
            ]);

        if ($request->vehicle_id === 'null') {//no existe

            $vehicleRequest = VehicleRequest::createFrom($request);

            $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());

            if($validate->fails()) {
                $vehicleRequest->failedValidation($validate);
            }

            //Set Vehicle State ID in stock
            $vehicleRequest->request->add(['state_id' => 10]);

            $vehicle = Vehicle::createVehicle($vehicleRequest);
            $vehicle = Vehicle::updateVehicle($vehicleRequest, $vehicle);

            $request->merge([
                'brand_id' => $vehicleRequest->brand_id,
                'model_id' => $vehicleRequest->model_id
            ]);

        } else {// existe pero no tiene contrato
            $vehicle = Vehicle::find($request->vehicle_id);
        }

        if ($request->has("vehicle_id"))
            $request->merge([
                "vehicle_id" => $vehicle->id
            ]);
        else
            $request->request->add([
                'vehicle_id' => $vehicle->id
            ]);

        // A sold vehicle (12) keeps its state when its purchase agreement is created afterwards
        $isSold = (int) $vehicle->state_id === 12;
        $saleRegistrationFee = $vehicle->registration_fee;

        $request->request->add(['state_id' => $isSold ? 12 : 10]);
        $vehicle->updateVehicle($request, $vehicle);

        if ($isSold) {
            self::restoreSaleRegistrationFee($vehicle->id, $saleRegistrationFee);
        }

        $vehicle = Vehicle::with(['client_purchase'])->find($vehicle->id);

        //Set VehicleClient ID
        if ($request->has("client_id"))
            $request->merge([
                "vehicle_client_id" => $vehicle->client_purchase->id
            ]);
        else
            $request->request->add([
                'vehicle_client_id' => $vehicle->client_purchase->id
            ]);

        VehiclePayment::createVehiclePayment($request);

        return $request;

    }

    public static function updatePurchase($request, $agreement) {
        //Update Vehicle Client.
        $vehicleClient = VehicleClient::find($request->vehicle_client_id);
        $vehicleClient->updateClient($request, $vehicleClient);
       
        //Update Vehicle.
        $request->request->add(['vehicle_id' => $vehicleClient->vehicle_id]);//agrega el vehiculo al request si existe
        $vehicleRequest = VehicleRequest::createFrom($request);

        $validate = Validator::make($vehicleRequest->all(), $vehicleRequest->rules(), $vehicleRequest->messages());
        if($validate->fails()){
            $vehicleRequest->failedValidation($validate);
        }

        $vehicle = Vehicle::find($vehicleClient->vehicle_id);
        $isSold = (int) $vehicle->state_id === 12;
        $saleRegistrationFee = $vehicle->registration_fee;

        $vehicle->updateVehicle($vehicleRequest, $vehicle);

        if ($isSold) {
            self::restoreSaleRegistrationFee($vehicle->id, $saleRegistrationFee);
        }

        //Update Vehicle Payment.
        $vehicle_payment = VehiclePayment::where('vehicle_id', $vehicle->id)->first();
        $vehicle_payment->updateVehiclePayment($request, $vehicle_payment);

        //Update Agreement Client.
        $agreementClient = AgreementClient::where('agreement_id', $agreement->id)->first();
        $agreementClient->updateClient($request, $agreementClient);
        
        return $request;

    }
    
    public static function createOffer($request) {

        if($request->save_client === 'true') {
            $request->supplier_id = 'null';
            $client = Client::createClient($request);
            $order_id = Client::where('supplier_id', $client->supplier_id)
                            ->withTrashed()
                            ->latest('order_id')
                            ->first()
                            ->order_id ?? 0;

            $client->order_id = $order_id + 1;
            $client->update();
        }

        $offer = Offer::createOffer($request);

        $request->request->add([
            'offer_id' => $offer->id
        ]);

        return $request;
    }

    public static function updateOffer($request, $agreement) {
        $offer = Offer::find($agreement->offer_id);
        $offer->updateOffer($request, $offer);

        $request->request->add([
            'offer_id' => $offer->id
        ]);

        //Update Agreement Client.
        $agreementClient = AgreementClient::where('agreement_id', $agreement->id)->first();
        $agreementClient->updateClient($request, $agreementClient);
    }

    public static function createCommission($request) {

        if($request->save_client === 'true') {
            $request->supplier_id = 'null';
            $client = Client::createClient($request);
            $order_id = Client::where('supplier_id', $client->supplier_id)
                            ->withTrashed()
                            ->latest('order_id')
                            ->first()
                            ->order_id ?? 0;

            $client->order_id = $order_id + 1;
            $client->update();
        }

        if ($request->has("client_id"))
            $request->merge([
                "client_id" => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
            ]);
        else
            $request->request->add([
                'client_id' => $request->save_client === 'true' ? $client->id : ($request->client_id === 'null' ? null : $request->client_id)
            ]);

        $commission = Commission::createCommission($request);

        $request->request->add([
            'commission_id' => $commission->id
        ]);

        return $request;
    }

    public static function updateCommission($request, $agreement) {
        $commission = Commission::find($agreement->commission_id);
        $commission->updateCommission($request, $commission);

        //Update Agreement Client.
        $agreementClient = AgreementClient::where('agreement_id', $agreement->id)->first();
        $agreementClient->updateClient($request, $agreementClient);
    }

    public static function createReminder($agreement, int $delaySeconds = 0) {
        $agreement = self::with(['agreement_type', 'agreement_client', 'token', 'supplier.user'])->find($agreement->id);

        if (!$agreement || !$agreement->token) {
            return null;
        }

        // Obtener datos de la empresa
        if ($agreement->supplier_id === null) {
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];

            $getValue = function ($cfg) {
                if (is_array($cfg)) return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value)) return $cfg->value;
                return '[]';
            };

            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);

            $decodeSafe = function ($raw) {
                $decoded = json_decode($raw);
                if (is_string($decoded)) $decoded = json_decode($decoded);
                if (!is_object($decoded)) $decoded = (object) [];
                return $decoded;
            };

            $company = $decodeSafe($companyRaw);
            $logoObj = $decodeSafe($logoRaw);
            $company->logo = $logoObj->logo ?? null;
            $logo = $company->logo ? asset('storage/' . $company->logo) : null;
        } else {
            $user = UserDetails::with(['user'])->where('user_id', $agreement->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;
            $logo = $user->user->userDetail->logo_url ?? null;
        }

        $signingUrl = env('APP_DOMAIN') . '/sign/' . $agreement->token->signing_token;

        $data = [
            'agreement' => $agreement,
            'signingUrl' => $signingUrl,
            'company' => $company,
            'user' => $agreement->agreement_client->fullname ?? '',
            'title' => 'Påminnelse: ' . strtolower($agreement->agreement_type->name),
            'icon' => asset('/images/agreements.png'),
            'logo' => $logo ?? null
        ];

        $clientEmail = $agreement->token->recipient_email;
        $typeName = $agreement->agreement_type->name ?? 'Avtal';
        $subject = 'Påminnelse: ' . $typeName . ' från ' . ($company->company ?? '');

        $job = \App\Jobs\SendEmailJob::dispatch(
            'emails.agreements.signature_request',
            $data,
            $clientEmail,
            $subject
        )->onQueue('emails');

        if ($delaySeconds > 0) {
            $job->delay(now()->addSeconds($delaySeconds));
        }

        $agreement->send_reminder = 1;
        $agreement->update();

        return $agreement;
    }

    public static function coordinates($agreement, $coordinateType) {
        switch ($agreement->agreement_type_id) {
            case 1: // Sales
                return $coordinateType === 'x' ? 14.5134 : 186.6954;
                break;
            case 2: // Purchase
                return $coordinateType === 'x' ? 57.3543 : 87.8653;
                break;
            case 3: // Commission
                return $coordinateType === 'x' ? 13.9134 : 89.5772;
                break;
            case 4: // Offer    
                return $coordinateType === 'x' ? 14.9134 : 84.1954;
                break;
            default:
                return null;
        }

    }
}
