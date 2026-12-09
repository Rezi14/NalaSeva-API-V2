<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateExaminationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && $this->user()->role === 'doctor';
    }

    public function rules(): array
    {
        return [
            'queue_id'  => 'sometimes|required|integer|exists:queues,id',
            'doctor_id' => 'sometimes|required|integer|exists:doctors,id',
            'complaint' => 'sometimes|required|string',
            'diagnosis' => 'sometimes|required|string',
            'treatment' => 'sometimes|required|string',
            'prescription_items' => 'sometimes|nullable|array',
            'prescription_items.*.medicine_id' => 'required_with:prescription_items|integer|exists:medicines,id',
            'prescription_items.*.quantity' => 'required_with:prescription_items|integer|min:1',
            'prescription_items.*.instruction' => 'required_with:prescription_items|string',
        ];
    }
}
