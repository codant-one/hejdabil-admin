<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\Request;

use App\Models\SupplierInvoice;
use App\Models\Supplier;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\UserDetails;
use App\Models\User;
use App\Models\Config;
use App\Models\Setting;
use App\Models\SupplierActivity;
use App\Models\Alert;

use App\Jobs\SendEmailJob;
use App\Services\CacheService;
use App\Services\TwilioSms;

class SupplierInvoiceController extends Controller
{

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {

            $limit = (int) $request->input('limit', 10);

            // Avoid invalid per-page values (0/negative) in paginator calculations.
            if ($limit !== -1)
                $limit = max(1, $limit);
        
            // Build full query with relations for pagination
            $query = SupplierInvoice::with([
                'supplier' => function ($q) {
                    $q->select('id', 'user_id', 'boss_id', 'deleted_at')
                      ->withTrashed()
                      ->with(['user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'deleted_at')->withTrashed()]);
                },
                'state:id,name',
                'user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')->withTrashed(),
                'user.userDetail:user_id,avatar_id,logo'
            ])->applyFilters(
                $request->only([
                    'search',
                    'orderByField',
                    'orderBy',
                    'supplier_id',
                    'state_id'
                ])
            );
            
            if ($limit == -1) {
                $allSupplierInvoices = $query->get();
                $perPage = max(1, $allSupplierInvoices->count());
                $supplierInvoices = new \Illuminate\Pagination\LengthAwarePaginator(
                    $allSupplierInvoices,
                    $allSupplierInvoices->count(),
                    $perPage,
                    1
                );
            } else {
                $supplierInvoices = $query->paginate($limit);
            }
          
            $supplier = $request->supplier_id
                ? Supplier::with(['user' => fn($u) => $u->select('id', 'name', 'last_name', 'email')->withTrashed()])
                    ->withTrashed()
                    ->find($request->supplier_id)
                : null;

            $supplier->supplier_name = trim(($supplier->user->name ?? '') . ' ' . ($supplier->user->last_name ?? ''));

            return response()->json([
                'success' => true,
                'data' => [
                    'supplierInvoices' => $supplierInvoices,
                    'supplierInvoicesTotalCount' => $supplierInvoices->total(),
                    'supplier' => $supplier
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
        try {

            $supplierInvoice = SupplierInvoice::createBilling($request);

            SupplierActivity::createActivity([
                'entity_id' => $supplierInvoice->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'create_suppliers_invoices',
                'title' => 'Faktura #'.$supplierInvoice->invoice_id.' - tillagd',
                'description' => 'En ny faktura har lagts till.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/suppliers/billings/'.$supplierInvoice->id,
                'metadata' => json_encode([
                    'billing_id' => $supplierInvoice->id,
                    'new_values' => $this->billingActivityValues($supplierInvoice),
                ])
            ]);

            return response()->json([
                'success' => true,
                'billing' => SupplierInvoice::with('state')->find($supplierInvoice->id)
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        try {

            $supplierInvoice = 
                SupplierInvoice::with([
                    'supplier' => function($query) {
                        $query->withTrashed()
                            ->with(['user' => function($query) {
                                $query->withTrashed();
                            }]);
                    },
                    'supplier.user.userDetail',
                    'state',
                    'user.userDetail'
                ])->find($id);

            if (!$supplierInvoice)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'supplierInvoice' => $supplierInvoice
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

            $billing = SupplierInvoice::with(['supplier', 'user'])->find($id);
        
            if (!$billing)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);

            $fields = [
                'invoice_id', 'invoice_date', 'due_date',
                'payment_terms', 'terms_and_conditions', 'billing_period',
                'subtotal', 'tax', 'total', 'rabatt', 'discount',
                'amount_discount', 'credit_id', 'is_sent', 'is_credit', 
                'amount_tax', 'sent_at'
            ];

            $oldValues = $this->billingActivityValues($billing);

            $billing = $billing->updateBilling($request, $billing);

            $newValues = $this->billingActivityValues($billing);

            SupplierActivity::createActivity([
                'entity_id' => $billing->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'update_suppliers_invoices',
                'title' => 'Faktura #'.$billing->invoice_id.' - uppdaterad',
                'description' => 'Fakturan har uppdaterats.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/suppliers/billings/'.$billing->id,
                'metadata' => json_encode([
                    'billing_id' => $billing->id,
                    'old_values' => $oldValues,
                    'new_values' => $newValues
                ])
            ]);
            
            return response()->json([
                'success' => true,
                'data' => [ 
                    'billing' => SupplierInvoice::with('state')->find($billing->id)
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
    public function destroy($id)
    {
        //
    }

    public function updateState($id)
    {
        try {

            $billing = SupplierInvoice::find($id);
        
            if (!$billing)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);
            
            $oldStateId = $billing->state_id;
            $billing->state_id = ($billing->state_id === 4 || $billing->state_id === 8) ? 7 : 4;
            $billing->update();

            $alerts = Alert::withTrashed()
                          ->where('supplier_id', $billing->supplier_id)
                          ->where('alert_id', $billing->id)
                          ->get();

            foreach ($alerts as $alert) {
                $alert = Alert::withTrashed()->find($alert->id);
                
                if (in_array((int) $billing->state_id, [4, 8], true)) { // sin pagar o vencida
                    if ($alert && $alert->trashed())
                        $alert->restore();
                } else { // pagada
                    if ($alert && !$alert->trashed())
                        $alert->delete();
                } 
            }

           SupplierActivity::createActivity([
                'entity_id' => $billing->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'update_suppliers_invoices_state',
                'title' => 'Faktura #'.$billing->invoice_id.' - ' . ($billing->state_id == 7 ? 'betald' : 'obetald'),
                'description' => $billing->state_id == 7 ? 'Markerades som betald.' : 'Markerades som obetald.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/suppliers/billings/'.$billing->id,
                'metadata' => json_encode([
                    'billing_id' => $billing->id,
                    'old_values' => ['state_id' => $oldStateId],
                    'new_values' => ['state_id' => $billing->state_id]
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'billing' => $billing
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

    public function credit($id)
    {
        try {

            $billing = SupplierInvoice::find($id);
        
            if (!$billing)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);

            $billing = SupplierInvoice::createCredit($billing);

            if (!$billing)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);

            SupplierActivity::createActivity([
                'entity_id' => $billing->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'create_suppliers_invoices_credit',
                'title' => 'Kreditfaktura #'.$billing->invoice_id.' - skapad',
                'description' => 'En kreditfaktura har skapats.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/suppliers/billings/'.$billing->id,
                'metadata' => json_encode([
                    'billing_id' => $billing->id,
                    'new_values' => [
                        'credit_id' => $billing->credit_id,
                        'invoice_id' => $billing->invoice_id,
                        'state_id' => $billing->state_id,
                    ],
                ]),
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'billing' => $billing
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

    public function replaceFile(Request $request, $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:pdf',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'feedback' => 'invalid_data',
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $billing = SupplierInvoice::find($id);

            if (!$billing) {
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Fakturan hittades inte'
                ], 404);
            }

            if (!$billing->file) {
                return response()->json([
                    'success' => false,
                    'feedback' => 'file_not_found',
                    'message' => 'Fakturan saknar filväg'
                ], 422);
            }

            $uploadedFile = $request->file('file');

            Storage::disk('public')->put($billing->file, file_get_contents($uploadedFile->getRealPath()));

            SupplierActivity::createActivity([
                'entity_id' => $billing->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'replace_suppliers_invoices_file',
                'title' => 'Faktura #'.$billing->invoice_id.' - fil ersatt',
                'description' => 'Fakturans fil har ersatts.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/suppliers/billings/'.$billing->id,
                'metadata' => json_encode([
                    'billing_id' => $billing->id
                ])
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Fakturan har ersatts',
                'data' => [
                    'billing' => $billing,
                ],
            ], 200);
        } catch (\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    public function all(Request $request): JsonResponse
    {
        try {

            $invoice_id = (int) (
                SupplierInvoice::latest('invoice_id')
                        ->first()
                        ->invoice_id ?? 0
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'suppliers' => CacheService::getActiveSuppliers(),
                    'invoices' => CacheService::getInvoices(),
                    'invoice_id' => $invoice_id + 1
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

    public function reminder($id): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAnyRole(['SuperAdmin', 'Administrator']) || !$user->can('edit suppliers')) {
            return response()->json([
                'success' => false, 
                'message' => 'Du har inte behörighet att skicka påminnelser.'
            ], 403);
        }

        $billing = SupplierInvoice::with('supplier.user')->find($id);
        if (!$billing) {
            return response()->json([
                'success' => false, 
                'message' => 'Fakturan hittades inte.'
            ], 404);
        }
        if ((int) $billing->state_id !== 8) {
            return response()->json([
                'success' => false, 
                'message' => 'Påminnelser kan endast skickas för förfallna fakturor.'
            ], 422);
        }

        try {
            $billing = SupplierInvoice::createReminder($billing);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return response()->json([
                'success' => false, 
                'message' => $exception->getMessage()
            ], 422);
        }

        SupplierActivity::createActivity([
            'entity_id' => $billing->id,
            'entity_type' => 'suppliers_invoices',
            'action_type' => 'create_reminder',
            'title' => 'Påminnelse #'.$billing->invoice_id.' - skickad',
            'description' => 'En påminnelse har skickats till leverantören.',
            'icon' => 'custom-facture',
            'route' => '/dashboard/admin/suppliers/billings/'.$billing->id,
            'metadata' => json_encode(['billing_id' => $billing->id, 'new_values' => ['email' => $billing->supplier->user->email]]),
        ]);

        return response()->json([
            'success' => true
        ]);
    }

    public function sendBilling(Request $request, $id)
    {
        try {

            $billing = SupplierInvoice::with(['supplier.user'])->find($id);
            $billing->is_sent = 1;
            $billing->sent_at = now();
            $billing->save();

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
            $logo = $company->logo ? asset('storage/' . $company->logo) : null;
            $userName = trim(($billing->supplier->user->name ?? '') . ' ' . ($billing->supplier->user->last_name ?? ''));

            $data = [
                'company' => $company,
                'user' => $userName !== '' ? $userName : ($billing->supplier->user->email ?? ''),
                'text' => 'Vi hoppas att detta meddelande får dig att må bra. <br> Vänligen notera att vi har genererat en ny faktura i ditt namn med följande uppgifter:',
                'billing' => $billing,
                'text_info' => 'Bifogat finns fakturan i PDF-format. Du kan ladda ner och granska den när som helst. <br> Om du har några frågor eller behöver mer information, tveka inte att kontakta oss.',
                'buttonText' => 'Ladda ner faktura',
                'pdfFile' => asset('storage/'.$billing->file),
                'title' => 'Ny faktura',
                'icon' => asset('/images/invoices.png'),
                'logo' => $logo
            ];


            $email = $request->email;
            $subject = 'Din faktura #'. $billing->invoice_id . ' är tillgänglig';
            
            $pathToFile = storage_path('app/public/' . $billing->file);
            $attachments = null;
            if (file_exists($pathToFile)) {
                $attachments = [[
                    'path' => $pathToFile,
                    'as' => Str::replaceFirst('pdfs/', '', $billing->file),
                    'mime' => 'application/pdf'
                ]];
            }
                
            // Send email asynchronously with attachments
            SendEmailJob::dispatch(
                'emails.invoices.notifications',
                $data,
                $email,
                $subject,
                null,
                null,
                $attachments
            );

            SupplierActivity::createActivity([
                'entity_id' => $billing->id,
                'entity_type' => 'suppliers_invoices',
                'action_type' => 'send_billing_email',
                'title' => 'Faktura #'.$billing->invoice_id.' - skickad',
                'description' => 'Fakturan skickades via e-post.',
                'icon' => 'custom-facture',
                'route' => '/dashboard/admin/billings/'.$billing->id,
                'metadata' => json_encode([
                    'billing_id' => $billing->id,
                    'new_values' => ['email' => $email]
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

    private function billingActivityValues(SupplierInvoice $billing): array
    {
        $billingValues = $billing->only([
            'invoice_id', 'invoice_date', 'due_date',
            'payment_terms', 'terms_and_conditions', 'billing_period',
            'subtotal', 'tax', 'total', 'rabatt', 'discount',
            'amount_discount', 'credit_id', 'is_sent', 'is_credit', 
            'amount_tax', 'sent_at'
        ]);

        $billingValues['state_id'] = $billing->state_id;
        $billingValues['detail'] = json_decode($billing->detail, true) ?? $billing->detail;

        return $billingValues;
    }
}
