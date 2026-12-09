<?php

declare(strict_types=1);

namespace App\Http\Requests\MatierePremiere;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Changement d'unité avec conversion : 1 unité actuelle = `facteur` unités nouvelles.
 */
class ChangerUniteMatiereRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('changerUnite', $this->route('matiere_premiere'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'unite_de_mesure_id' => [
                'required',
                'integer',
                'exists:unites_de_mesure,id',
                Rule::notIn([$this->route('matiere_premiere')->unite_de_mesure_id]),
            ],
            'facteur' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'unite_de_mesure_id.not_in' => 'La matière est déjà suivie dans cette unité.',
            'facteur.gt' => 'Le facteur doit être strictement positif.',
        ];
    }
}
