<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

use App\Models\Vehicle;

class VehicleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isSupplier = auth()->check() && auth()->user()->getRoleNames()[0] === 'Supplier';
        $isUser = auth()->check() && auth()->user()->getRoleNames()[0] === 'User';

        $supplierId = match (true) {
            $isSupplier => auth()->user()->supplier->id,
            $isUser => auth()->user()->supplier->boss_id,
            $this->supplier_id === 'null' || $this->supplier_id === null => null,
            default => $this->supplier_id,
        };

        $vehicleId = $this->route('id')
            ?? $this->route('vehicle')
            ?? $this->input('vehicle_id')
            ?? $this->input('id');

        $rules = [
            'reg_num' => [
                'required',
                Rule::unique('vehicles')->where(function ($query) use ($supplierId) {
                    if ($supplierId === null) {
                        return $query->whereNull('supplier_id');
                    }

                    return $query->where('supplier_id', $supplierId);
                })->ignore($vehicleId, 'id'),
            ]
        ];

        return $rules;
    }

    public function messages()
    {
        return [
            'reg_num.required' => 'Reg nr är obligatoriskt',
            'reg_num.unique' => 'Fordonsnumret är redan registrerat',
        ];
    }

    /**
    * Get the error messages for the defined validation rules.*
    * @return array
    */
    public function failedValidation(Validator $validator)
    {
        $feedback = 'params_validation_failed';
        $redirect = null;
        $purchaseAgreement = null;

        if ($validator->errors()->has('reg_num') && $this->reg_num) {
            $isSupplier = auth()->check() && auth()->user()->getRoleNames()[0] === 'Supplier';
            $isUser = auth()->check() && auth()->user()->getRoleNames()[0] === 'User';

            $supplierId = match (true) {
                $isSupplier => auth()->user()->supplier->id,
                $isUser => auth()->user()->supplier->boss_id,
                $this->supplier_id === 'null' || $this->supplier_id === null => null,
                default => $this->supplier_id,
            };

            $existing = Vehicle::where('reg_num', $this->reg_num)
                ->when($supplierId === null, fn($q) => $q->whereNull('supplier_id'), fn($q) => $q->where('supplier_id', $supplierId))
                ->first();

            if ($existing) {
                // Only for the validateRegNum endpoint: an existing vehicle without a contract
                // of this type is not an error, so its id is returned to be selected
                $this->allowVehicleWithoutAgreement($existing);

                $validator->errors()->forget('reg_num');

                $message = match ((int) $existing->state_id) {
                    10 => 'Detta fordon är redan markerat som befintligt i lager.',
                    12 => 'Detta fordon är redan markerat som sålt.',
                    default => 'Fordonsnumret är redan registrerat',
                };

                $validator->errors()->add('reg_num', $message);
                $feedback = 'vehicle_already_exists';
                $redirect = $existing->state_id === 10 ? 'dashboard-admin-stock' : ($existing->state_id === 12 ? 'dashboard-admin-sold' : null);

                if ($this->filled('payout_id') && (int) $this->agreement_type_id === 2 && (int) $existing->state_id === 10
                    && $existing->payout_id === null) {
                    $purchaseAgreement = $existing->agreement_purchase()
                        ->where('agreement_type_id', 2)
                        ->where('supplier_id', $supplierId)
                        ->whereNull('payout_id')
                        ->whereHas('vehicle_client', fn ($query) => $query->where('vehicle_id', $existing->id))
                        ->first(['id', 'agreement_id']);
                }
            }
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'feedback' => $feedback,
            'redirect' => $redirect,
            'message' => implode (', ', $validator->errors()->all()),
            'purchase_agreement' => $purchaseAgreement,
        ], 400));
    }

    /**
     * Stops the validation with a successful response when the vehicle has no
     * agreement of the requested type. Does nothing on any other route.
     */
    private function allowVehicleWithoutAgreement(Vehicle $vehicle): void
    {
        if (!$this->routeIs('vehicles.validateRegNum')) {
            return;
        }

        $column = match ((int) $this->input('agreement_type_id')) {
            1 => 'agreement_sale_id',
            2 => 'agreement_purchase_id',
            default => null,
        };

        if ($column === null || $vehicle->{$column} !== null) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'success' => true,
            'vehicle_id' => $vehicle->id
        ], 200));
    }

}