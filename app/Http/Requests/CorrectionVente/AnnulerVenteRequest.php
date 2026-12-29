<?php

declare(strict_types=1);

namespace App\Http\Requests\CorrectionVente;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AnnulerVenteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('corriger', $this->route('commande'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'max:1000']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['motif.required' => 'Indiquez pourquoi cette vente est annulée.'];
    }
}
