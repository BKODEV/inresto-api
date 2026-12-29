<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionCaisse;

use App\Models\SessionCaisse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FermerSessionCaisseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $session = $this->route('session');

        // Une saisie différée se ferme sous la permission qui l'a ouverte.
        if ($this->sessionEnSaisieDifferee()) {
            return $this->user()->can('saisieDifferee', [SessionCaisse::class, $session->caisse]);
        }

        return $this->user()->can('update', $session);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Un constaté par contenant. Rien n'est obligatoire : tous les
            // modes ne sont pas vérifiables le soir même — un virement arrive à
            // la banque quand il arrive. Un mode laissé de côté ressort « non
            // rapproché » sur le rapport, au lieu d'un écart inventé.
            'rapprochements' => ['sometimes', 'array'],
            'rapprochements.*.mode_de_paiement_id' => [
                'required',
                'integer',
                Rule::exists('modes_de_paiement', 'id'),
            ],
            'rapprochements.*.montant_constate' => ['nullable', 'numeric', 'min:0'],
            // Passer outre le compte d'un contenant. Réservé à qui en a la
            // permission : savoir fermer une caisse ne doit pas suffire à
            // contourner le contrôle.
            'forcer' => [
                'sometimes',
                'boolean',
                Rule::prohibitedIf(fn (): bool => $this->user()->cannot('forcer', $this->route('session'))),
            ],
            // Un forçage sans explication ne vaut pas mieux qu'un trou : la
            // trace n'a d'intérêt que si elle dit pourquoi.
            'motif_forcage' => [
                Rule::requiredIf(fn (): bool => $this->boolean('forcer')),
                'nullable',
                'string',
                'max:500',
            ],
            'notes' => ['nullable', 'string'],
            // Saisie différée : la fin de l'intervalle rattrapé, choisie à la
            // fermeture. Sans objet pour une session ordinaire, close à l'instant.
            'date_fin' => [
                Rule::requiredIf(fn (): bool => $this->sessionEnSaisieDifferee()),
                Rule::prohibitedIf(fn (): bool => ! $this->sessionEnSaisieDifferee()),
                'nullable',
                'date',
                'before_or_equal:now',
                'after:'.($this->sessionEnSaisieDifferee() ? $this->route('session')->ouvert_le->toIso8601String() : '1970-01-01'),
            ],
            // Fermer malgré des notes servies non réglées, en les reportant sur
            // la session suivante. Permission dédiée ; un motif est exigé.
            'reporter_impayes' => [
                'sometimes',
                'boolean',
                Rule::prohibitedIf(fn (): bool => $this->user()->cannot('reporterImpayes', $this->route('session'))),
            ],
            'motif_report' => [
                Rule::requiredIf(fn (): bool => $this->boolean('reporter_impayes')),
                'nullable',
                'string',
                'max:500',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'forcer.prohibited' => 'Vous n\'êtes pas autorisé à fermer une caisse sans tout compter.',
            'motif_forcage.required' => 'Expliquez pourquoi la fermeture est forcée.',
            'date_fin.required' => 'Indiquez la fin de la période rattrapée.',
            'date_fin.prohibited' => 'Seule une saisie différée se ferme à une date choisie.',
            'date_fin.before_or_equal' => 'La fin de la période rattrapée ne peut pas être dans le futur.',
            'date_fin.after' => 'La fin de la période rattrapée doit suivre son ouverture.',
            'reporter_impayes.prohibited' => 'Vous n\'êtes pas autorisé à reporter des notes non réglées.',
            'motif_report.required' => 'Expliquez pourquoi ces notes sont reportées (ex. résident appt B12, paiera demain).',
        ];
    }

    private function sessionEnSaisieDifferee(): bool
    {
        $session = $this->route('session');

        return $session instanceof SessionCaisse && $session->estSaisieDifferee();
    }
}
