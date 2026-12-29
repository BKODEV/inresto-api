<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionCaisse;

use App\Models\Caisse;
use App\Models\SessionCaisse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ouverture d'une session de rattrapage, à une date passée.
 *
 * Comme pour l'ouverture ordinaire, la caisse est passée à la policy pour
 * borner au périmètre ; absente, c'est `rules()` qui répond 422.
 */
class OuvrirSessionDiffereeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $caisse = Caisse::query()->find($this->input('caisse_id'));

        return $this->user()->can('saisieDifferee', [SessionCaisse::class, $caisse]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $joursMax = (int) config('inresto.saisie_differee.jours_max', 31);

        return [
            'caisse_id' => ['required', 'integer', 'exists:caisses,id'],
            'ouvert_le' => [
                'required',
                'date',
                'before:now',
                'after_or_equal:'.now()->subDays($joursMax)->startOfDay()->toIso8601String(),
            ],
            'fonds_initial' => ['sometimes', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $joursMax = (int) config('inresto.saisie_differee.jours_max', 31);

        return [
            'ouvert_le.before' => 'Une saisie différée commence dans le passé.',
            'ouvert_le.after_or_equal' => "Une saisie différée ne remonte pas à plus de {$joursMax} jours.",
        ];
    }
}
