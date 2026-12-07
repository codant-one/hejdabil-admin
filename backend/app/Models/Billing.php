<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

use App\Jobs\SendEmailJob;
use Carbon\Carbon;
use PDF;

use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\UserDetails;
use App\Models\User;
use App\Models\Config;
use App\Models\Setting;
use App\Models\SettingColor;
use App\Models\SettingBilling;

class Billing extends Model
{
    use HasFactory, SoftDeletes;

    private const BILLING_SMS_COMPANY_PLACEHOLDER = '{Företagsnamn}';
    private const DEFAULT_BILLING_SMS_MESSAGE = 'Du har fått en faktura från {Företagsnamn}.';
    private const DEFAULT_BILLING_COMPANY_NAME = 'Bilflogg Sverige AB';
    private const DEFAULT_BILLING_TERMS_AND_CONDITIONS = 'Efter förfallodagen debiteras ränta enligt räntelagen';

    protected $guarded = [];

    protected static function booted(): void
    {
        // The file is only removed when the record leaves the trash for good
        static::forceDeleted(function (self $billing) {
            if ($billing->file) {
                deleteFile($billing->file);
            }
        });
    }

    /**** Relationship ****/
    public function user() {
        return $this->belongsTo(User::class, 'user_id', 'id')->withTrashed();
    }

    public function client() {
        return $this->belongsTo(Client::class, 'client_id', 'id')->withTrashed();
    }

    public function supplier() {
        return $this->belongsTo(Supplier::class, 'supplier_id', 'id');
    }

    public function state() {
        return $this->belongsTo(State::class, 'state_id', 'id');
    }

    /**** Scopes ****/
    public function scopeWhereSearch($query, $search) {
        $query->where(function($query) use ($search) {
            $query->whereHas('client', function ($q) use ($search) {
                $q->withTrashed()
                  ->where(function ($query) use ($search) {
                      $query->where('fullname', 'LIKE', '%' . $search . '%');
                  });
            })
            ->orWhereHas('supplier', function ($q) use ($search) {
                $q->withTrashed()
                  ->whereHas('user', function ($q) use ($search) {
                      $q->withTrashed()
                        ->where(function ($query) use ($search) {
                            $query->where('name', 'LIKE', '%' . $search . '%')
                                  ->orWhere('last_name', 'LIKE', '%' . $search . '%')
                                  ->orWhere('email', 'LIKE', '%' . $search . '%');
                        });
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
            ->orWhere('invoice_id', 'LIKE', '%' . $search . '%')
            ->orWhere('invoice_date', 'LIKE', '%' . $search . '%')
            ->orWhere('due_date', 'LIKE', '%' . $search . '%')
            ->orWhere('detail', 'LIKE', '%' . $search . '%')
            ->orWhere('total', 'LIKE', '%' . $search . '%');
        });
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

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('client_id') !== null) {
            $query->where('client_id', $filters->get('client_id'));
        }

        if ($filters->get('state_id') !== null) {
            if($filters->get('state_id') === '7') {
                $query->where(function($q) {
                    $q->where('state_id', 7)
                      ->orWhere('state_id', 9);
                });
            } else {
                $query->where('state_id', $filters->get('state_id'));
            }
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

    /**** Public methods ****/
    public static function createBilling($request) {

        $details = array_map(function($item) {
            $decoded = json_decode($item, true);
            
            if (isset($decoded['note'])) {
                return [$decoded]; // Devuelve el objeto de nota directamente
            }

            return array_map(function($value, $key) {
                return [
                    'id' => $key,
                    'value' => in_array($key, [3, 4]) ? number_format($value, 2, '.', '') : $value
                ];
            }, $decoded, array_keys($decoded));
        }, $request->details);

        $isSupplier = Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier';
        $isUser = Auth::user()->getRoleNames()[0] === 'User';
        $supplier_id = match (true) {
            $request->supplier_id === 'null' && $isSupplier => Auth::user()->supplier->id,
            $isUser => Auth::user()->supplier->boss_id,
            $request->supplier_id === 'null' => null,
            default => $request->supplier_id,
        };
        $dueDate = Carbon::parse($request->due_date);

        $billing = self::create([
            'user_id' => Auth::user()->id, 
            'supplier_id' => $supplier_id,
            'state_id' => $dueDate->isPast() ? 8 : 4,
            'client_id' =>  $request->client_id,
            'invoice_id' =>  $request->invoice_id,
            'invoice_date' =>  $request->invoice_date,
            'due_date' =>  $request->due_date,
            'payment_terms' =>  $request->payment_terms . ' dagar netto',
            'terms_and_conditions' => $request->terms_and_conditions,
            'reference' => $request->reference === 'null' ? null : $request->reference,
            'subtotal' =>  $request->subtotal,
            'tax' =>  $request->tax,
            'total' =>  $request->total,
            'rabatt' =>  $request->rabatt,
            'discount' =>  $request->discount,
            'amount_discount' =>  $request->amount_discount,
            'amount_tax' => ($request->tax * $request->subtotal) / 100,
            'detail' => json_encode($details, true),
        ]);

        $billing = self::with(['supplier.user', 'user.userDetail'])->find($billing->id);
        $types = Invoice::all();
        $details = json_decode($billing->detail, true);

        if($supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            $configColor   = Config::getByKey('color')    ?? ['value' => '[]'];
            $configBillings = Config::getByKey('billings')    ?? ['value' => '[]'];
            
            // Extraer el "value" soportando array u object
            $getValue = function ($cfg) {
                if (is_array($cfg)) 
                    return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value))
                    return $cfg->value;
                return '[]';
            };
            
            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);
            $colorRaw   = $getValue($configColor);
            $billingsRaw   = $getValue($configBillings);
            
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
            $colorObj   = $decodeSafe($colorRaw);
            $billingsObj   = $decodeSafe($billingsRaw);

            $company->logo = $logoObj->logo ?? null;
            $company->type = $billingsObj->type ?? 1;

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
            $user = UserDetails::with(['user'])->where('user_id', $billing->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;

            $setting = Setting::where('supplier_id', $billing->supplier_id)->first();
            $company->theme = $setting->theme ?? 0;

            if($setting && $setting->setting_color_id) {//existe un id de color
                $color = SettingColor::find($setting->setting_color_id);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $setting->primary_color ?? '#29ABE2';
                $company->secondary_color = $setting->secondary_color ?? '#E3F4FB';
            }

            if($setting && $setting->setting_billing_id) {//existe un id de billing
                $billingSetting = SettingBilling::find($setting->setting_billing_id);

                $company->type = $billingSetting ? $billingSetting->type : 1;
            } else {
                $company->type = 1; // Default type if not set
            }

        }

        foreach($details as $row)
            $invoices[] = $row;

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755,true);
        } //create a folder

        switch ($company->type) {
            case 1:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 2:
                PDF::loadView('pdfs.invoices.modern1', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 3:
                PDF::loadView('pdfs.invoices.modern2', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 4:
                PDF::loadView('pdfs.invoices.compact', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            default:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
        }

        $billing->file = 'pdfs/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf';
        $billing->update();

        self::syncNextInvoiceIdSetting($supplier_id, (int) $billing->invoice_id);

        return $billing;
    }

    public static function updateBilling($request, $billing) {

        $details = array_map(function($item) {
            $decoded = json_decode($item, true);
            
            if (isset($decoded['note'])) {
                return [$decoded]; // Devuelve el objeto de nota directamente
            }

            return array_map(function($value, $key) {
                return [
                    'id' => $key,
                    'value' => in_array($key, [3, 4]) ? number_format($value, 2, '.', '') : $value
                ];
            }, $decoded, array_keys($decoded));
        }, $request->details);

        $isSupplier = Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier';
        $isUser = Auth::user()->getRoleNames()[0] === 'User';
        $supplier_id = match (true) {
            $request->supplier_id === 'null' && $isSupplier => Auth::user()->supplier->id,
            $isUser => Auth::user()->supplier->boss_id,
            $request->supplier_id === 'null' => null,
            default => $request->supplier_id,
        };
        $dueDate = Carbon::parse($request->due_date);

        $billing->update([
            'supplier_id' => $supplier_id,
            'state_id' => $dueDate->isPast() ? 8 : 4,
            'client_id' =>  $request->client_id,
            'invoice_id' =>  $request->invoice_id,
            'invoice_date' =>  $request->invoice_date,
            'due_date' =>  $request->due_date,
            'payment_terms' =>  $request->payment_terms . ' dagar netto',
            'terms_and_conditions' => $request->terms_and_conditions,
            'reference' => $request->reference === 'null' ? null : $request->reference,
            'subtotal' =>  $request->subtotal,
            'tax' =>  $request->tax,
            'total' =>  $request->total,
            'rabatt' =>  $request->rabatt,
            'discount' =>  $request->discount,
            'amount_discount' =>  $request->amount_discount,
            'amount_tax' => ($request->tax * $request->subtotal) / 100,
            'detail' => json_encode($details, true),
        ]);

        $billing = self::with(['supplier.user'])->find($billing->id);
        $types = Invoice::all();
        $details = json_decode($billing->detail, true);

        if($billing->supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            $configColor   = Config::getByKey('color')    ?? ['value' => '[]'];
            $configBillings = Config::getByKey('billings')    ?? ['value' => '[]'];
            
            // Extraer el "value" soportando array u object
            $getValue = function ($cfg) {
                if (is_array($cfg)) 
                    return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value))
                    return $cfg->value;
                return '[]';
            };
            
            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);
            $colorRaw   = $getValue($configColor);
            $billingsRaw   = $getValue($configBillings);
            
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
            $colorObj   = $decodeSafe($colorRaw);
            $billingsObj   = $decodeSafe($billingsRaw);
            
            $company->logo = $logoObj->logo ?? null;
            $company->type = $billingsObj->type ?? 1;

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
            $user = UserDetails::with(['user'])->where('user_id', $billing->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;

            $setting = Setting::where('supplier_id', $billing->supplier_id)->first();
            $company->theme = $setting->theme ?? 0;

            if($setting && $setting->setting_color_id) {//existe un id de color
                $color = SettingColor::find($setting->setting_color_id);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $setting->primary_color ?? '#29ABE2';
                $company->secondary_color = $setting->secondary_color ?? '#E3F4FB';
            }

            if($setting && $setting->setting_billing_id) {//existe un id de billing
                $billingSetting = SettingBilling::find($setting->setting_billing_id);

                $company->type = $billingSetting ? $billingSetting->type : 1;
            } else {
                $company->type = 1; // Default type if not set
            }
        }

        foreach($details as $row)
            $invoices[] = $row;

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755,true);
        } //create a folder

        switch ($company->type) {
            case 1:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 2:
                PDF::loadView('pdfs.invoices.modern1', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 3:
                PDF::loadView('pdfs.invoices.modern2', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 4:
                PDF::loadView('pdfs.invoices.compact', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
                break;
            default:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf');
        }

        $billing->file = 'pdfs/'.Str::slug($company->company).'-faktura-'.$billing->invoice_id.'.pdf';
        $billing->update();

        return $billing;
    }

    public static function createCredit($billing) {
        $maxInvoiceId = is_null($billing->supplier_id)
            ? (self::whereNull('supplier_id')->max('invoice_id') ?? 0)
            : (self::where('supplier_id', $billing->supplier_id)->max('invoice_id') ?? 0);
        $invoice_id = ((int) $maxInvoiceId) + 1;

        $array = json_decode($billing->detail, true);

        if (is_array($array)) {
            foreach ($array as &$group) {
                if (!is_array($group))
                    continue;

                foreach ($group as &$item) {
                    if (!is_array($item) || !isset($item['id']))
                        continue;

                    if ($item['id'] == 3 || $item['id'] == 4) {
                        $numericValue = is_numeric($item['value']) ? (float)$item['value'] : null;
                        if ($numericValue !== null) {
                            $item['value'] = '-' . ltrim((string) $item['value'], '-');
                        }
                    }
                }
                unset($item);
            }
            unset($group);
        }

        // Marcar la factura original como crédito
        $oldBilling = self::find($billing->id);
        $oldBilling->update([
            'is_credit' => 1,
            'state_id' => 7
        ]);

        $billing = self::create([
            'user_id' => $billing->user_id,
            'supplier_id' => $billing->supplier_id,
            'client_id' =>  $billing->client_id,
            'state_id' => 9,
            'credit_id' => $billing->id,
            'invoice_id' =>  $invoice_id,
            'invoice_date' => now(),
            'due_date' =>  now(),
            'payment_terms' =>  '0 dagar netto',
            'terms_and_conditions' => $billing->terms_and_conditions,
            'reference' => $billing->reference,
            'rabatt' =>  $billing->rabatt,
            'discount' =>  $billing->discount,
            'amount_discount' =>  $billing->amount_discount,
            'amount_tax' => '-' . $billing->amount_tax,
            'subtotal' => '-' . $billing->subtotal,
            'tax' =>  $billing->tax,
            'total' =>  '-' . $billing->total,
            'detail' => json_encode($array, true)
        ]);    

        $billing = self::with(['supplier.user'])->find($billing->id);
        $types = Invoice::all();
        $details = json_decode($billing->detail, true);

        if($billing->supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            $configColor   = Config::getByKey('color')    ?? ['value' => '[]'];
            $configBillings = Config::getByKey('billings')    ?? ['value' => '[]'];
            
            // Extraer el "value" soportando array u object
            $getValue = function ($cfg) {
                if (is_array($cfg)) 
                    return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value))
                    return $cfg->value;
                return '[]';
            };
            
            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);
            $colorRaw   = $getValue($configColor);
            $billingsRaw   = $getValue($configBillings);
            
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
            $colorObj   = $decodeSafe($colorRaw);
            $billingsObj   = $decodeSafe($billingsRaw);
            
            $company->logo = $logoObj->logo ?? null;
            $company->type = $billingsObj->type ?? 1;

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
            $user = UserDetails::with(['user'])->where('user_id', $billing->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;

            $setting = Setting::where('supplier_id', $billing->supplier_id)->first();
            $company->theme = $setting->theme ?? 0;

            if($setting && $setting->setting_color_id) {//existe un id de color
                $color = SettingColor::find($setting->setting_color_id);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $setting->primary_color ?? '#29ABE2';
                $company->secondary_color = $setting->secondary_color ?? '#E3F4FB';
            }

            if($setting && $setting->setting_billing_id) {//existe un id de billing
                $billingSetting = SettingBilling::find($setting->setting_billing_id);

                $company->type = $billingSetting ? $billingSetting->type : 1;
            } else {
                $company->type = 1; // Default type if not set
            }
        }

        foreach($details as $row)
            $invoices[] = $row;

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755,true);
        } //create a folder

        switch ($company->type) {
            case 1:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 2:
                PDF::loadView('pdfs.invoices.modern1', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 3:
                PDF::loadView('pdfs.invoices.modern2', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 4:
                PDF::loadView('pdfs.invoices.compact', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf');
                break;
            default:
                PDF::loadView('pdfs.invoices.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf');
        }

        $billing->file = 'pdfs/'.Str::slug($company->company).'-kredit-faktura-'.$billing->invoice_id.'.pdf';
        $billing->update();

        return $billing;
    }

    public static function createReminder($billing, int $delaySeconds = 0) {

        $billing = self::with(['supplier.user'])->find($billing->id);
        $types = Invoice::all();
        $details = json_decode($billing->detail, true);
        
        if($billing->supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            $configColor   = Config::getByKey('color')    ?? ['value' => '[]'];
            $configBillings = Config::getByKey('billings')    ?? ['value' => '[]'];
            
            // Extraer el "value" soportando array u object
            $getValue = function ($cfg) {
                if (is_array($cfg)) 
                    return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value))
                    return $cfg->value;
                return '[]';
            };
            
            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);
            $colorRaw   = $getValue($configColor);
            $billingsRaw   = $getValue($configBillings);
            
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
            $colorObj   = $decodeSafe($colorRaw);
            $billingsObj   = $decodeSafe($billingsRaw);
            
            $company->logo = $logoObj->logo ?? null;
            $company->type = $billingsObj->type ?? 1;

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
            $user = UserDetails::with(['user'])->where('user_id', $billing->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;

            $setting = Setting::where('supplier_id', $billing->supplier_id)->first();
            $company->theme = $setting->theme ?? 0;

            if($setting && $setting->setting_color_id) {//existe un id de color
                $color = SettingColor::find($setting->setting_color_id);

                $company->primary_color = $color->primary ?? '#29ABE2';
                $company->secondary_color = $color->secondary ?? '#E3F4FB';
            } else {
                $company->primary_color = $setting->primary_color ?? '#29ABE2';
                $company->secondary_color = $setting->secondary_color ?? '#E3F4FB';
            }

            if($setting && $setting->setting_billing_id) {//existe un id de billing
                $billingSetting = SettingBilling::find($setting->setting_billing_id);

                $company->type = $billingSetting ? $billingSetting->type : 1;
            } else {
                $company->type = 1; // Default type if not set
            }
        }

        foreach($details as $row)
            $invoices[] = $row;

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755,true);
        } //create a folder

        switch ($company->type) {
            case 1:
                PDF::loadView('pdfs.reminders.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 2:
                PDF::loadView('pdfs.reminders.modern1', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 3:
                PDF::loadView('pdfs.reminders.modern2', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf');
                break;
            case 4:
                PDF::loadView('pdfs.reminders.compact', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf');
                break;
            default:
                PDF::loadView('pdfs.reminders.classic', compact('company', 'billing', 'types', 'invoices'))->save(storage_path('app/public/pdfs').'/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf');
        }

        $billing->reminder = 'pdfs/'.Str::slug($company->company).'-påminnelse-faktura-'.$billing->invoice_id.'.pdf';
        $billing->update();

        self::sendMail($billing, $delaySeconds);

        return $billing;
    }

    public static function deleteBilling($id) {
        self::deleteBillings(array($id));
    }

    public static function deleteBillings($ids) {
        foreach ($ids as $id) {
            $billing = self::find($id);
            $billing->delete();
        }
    }

    public static function sendMail($billing, int $delaySeconds = 0) {
      
        $billing = self::with(['client', 'supplier.user'])->find($billing->id);

        if($billing->supplier_id === null) {
            //Admin
            $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
            $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];
            
            // Extraer el "value" soportando array u object
            $getValue = function ($cfg) {
                if (is_array($cfg)) 
                    return $cfg['value'] ?? '[]';
                if (is_object($cfg) && isset($cfg->value))
                    return $cfg->value;
                return '[]';
            };
            
            $companyRaw = $getValue($configCompany);
            $logoRaw    = $getValue($configLogo);
            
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
            
            $company->logo = $logoObj->logo ?? null;
            $logo = $logoObj->logo ? asset('storage/' . $logoObj->logo) : null;
        } else {
            $user = UserDetails::with(['user'])->where('user_id', $billing->supplier->user_id)->first();
            $company = $user->user->userDetail;
            $company->email = $user->user->email;
            $company->name = $user->user->name;
            $company->last_name = $user->user->last_name;
            $logo = $user->user->userDetail->logo_url ?? null;
        }
        
        $data = [
            'company' => $company,
            'user' => $billing->client->fullname,
            'text' =>  'Vi hoppas att detta meddelande är till hjälp. <br> Vi skulle vilja informera dig om att följande faktura har förfallit på grund av utebliven betalning inom den fastställda tidsfristen:',
            'billing' => $billing,
            'text_info' => 'Vi har bifogat en kopia av fakturan i PDF-format för din referens. <br> Vi vill påminna er om att ni kan kontakta oss om ni vill rätta till er situation eller om ni har några frågor om denna faktura. Vi är här för att hjälpa till.',
            'buttonText' => 'Ladda ner faktura',
            'pdfFile' => asset('storage/'.$billing->reminder),
            'title' => 'Förfallen faktura',
            'icon' => asset('/images/invoice-failed.png'),
            'logo' => $logo
        ];

        $clientEmail = $billing->client->email;
        $subject = 'Påminnelse: förfallen faktura från ' . $company->company;

        try {
            $pathToFile = storage_path('app/public/' . $billing->reminder);
            $attachments = [];

            if (file_exists($pathToFile)) {
                $attachments[] = [
                    'path' => $pathToFile,
                    'as' => Str::replaceFirst('pdfs/', '', $billing->reminder),
                    'mime' => 'application/pdf',
                ];
            }

            $job = SendEmailJob::dispatch(
                'emails.invoices.reminder',
                $data,
                $clientEmail,
                $subject,
                null,
                null,
                $attachments
            )->onQueue('emails');

            if ($delaySeconds > 0) {
                $job->delay(now()->addSeconds($delaySeconds));
            }

            return true;
        } catch (\Exception $e){
            Log::info("Error mail => ". $e);
            return false;
        }
        
         
    }

    
    private static function decodeConfigValue($rawValue): array
    {
        $decoded = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;

        if (is_string($decoded))
            $decoded = json_decode($decoded, true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function syncNextInvoiceIdSetting($supplierId, int $currentInvoiceId): void
    {
        $nextInvoiceId = max(1, $currentInvoiceId + 1);

        if (is_null($supplierId)) {
            $config = Config::firstOrNew([
                'key' => 'featured_billings',
            ]);

            $configValue = self::decodeConfigValue($config->value ?? '[]');
            $configValue['invoice_id'] = $nextInvoiceId;
            $config->value = json_encode($configValue);
            $config->save();

            return;
        }

        $setting = Setting::where('supplier_id', $supplierId)->first();

        if ($setting && $setting->setting_billing_id) {
            $settingBilling = SettingBilling::query()->find($setting->setting_billing_id);

            if ($settingBilling) {
                $updates = [
                    'invoice_id' => $nextInvoiceId,
                    ...self::missingSettingBillingDefaults($settingBilling, $supplierId, $nextInvoiceId),
                ];

                $settingBilling->update($updates);

                return;
            }
        }

        $settingBilling = SettingBilling::create(
            self::defaultSettingBillingValues($supplierId, $nextInvoiceId)
        );

        Setting::query()->updateOrCreate([
            'supplier_id' => $supplierId,
        ], [
            'user_id' => Auth::id(),
            'setting_billing_id' => $settingBilling->id,
        ]);
    }

    private static function defaultSettingBillingValues(?int $supplierId, int $nextInvoiceId): array
    {
        return [
            'type' => 1,
            'due_dates' => 5,
            'terms_and_conditions' => self::DEFAULT_BILLING_TERMS_AND_CONDITIONS,
            'sms_message' => self::replaceBillingCompanyPlaceholder(
                self::DEFAULT_BILLING_SMS_MESSAGE,
                self::resolveBillingCompanyName($supplierId)
            ),
            'send_reminder' => 1,
            'send_notifications' => 0,
            'invoice_id' => $nextInvoiceId,
        ];
    }

    private static function missingSettingBillingDefaults(SettingBilling $settingBilling, ?int $supplierId, int $nextInvoiceId): array
    {
        $defaults = self::defaultSettingBillingValues($supplierId, $nextInvoiceId);
        $missingDefaults = [];

        foreach ($defaults as $field => $defaultValue) {
            if ($field === 'invoice_id') {
                continue;
            }

            $currentValue = $settingBilling->{$field};

            if (is_null($currentValue) || (is_string($currentValue) && trim($currentValue) === '')) {
                $missingDefaults[$field] = $defaultValue;
            }
        }

        return $missingDefaults;
    }

    private static function resolveBillingCompanyName(?int $supplierId): string
    {
        if (!$supplierId) {
            return self::DEFAULT_BILLING_COMPANY_NAME;
        }

        $supplierUserId = Supplier::withTrashed()
            ->whereKey($supplierId)
            ->value('user_id');

        if (!$supplierUserId) {
            return self::DEFAULT_BILLING_COMPANY_NAME;
        }

        $companyName = UserDetails::query()
            ->where('user_id', $supplierUserId)
            ->value('company');

        return trim((string) $companyName) ?: self::DEFAULT_BILLING_COMPANY_NAME;
    }

    private static function replaceBillingCompanyPlaceholder(string $message, string $companyName): string
    {
        $resolvedCompanyName = trim($companyName) ?: self::DEFAULT_BILLING_COMPANY_NAME;

        return str_replace(self::BILLING_SMS_COMPANY_PLACEHOLDER, $resolvedCompanyName, $message);
    }
}
