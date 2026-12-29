<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionCaisse;

use App\Enums\Statut;
use App\Models\ModeDePaiement;
use App\Models\SessionCaisse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Une note complète d'une saisie différée : table, plats, règlement.
 */
class SaisirNoteDiffereeRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var SessionCaisse $session */
        $session = $this->route('session');

        return $this->user()->can('saisieDifferee', [SessionCaisse::class, $session->caisse]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'table_id' => ['required', 'integer', 'exists:tables_salle,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lignes' => ['required', 'array', 'min:1', 'max:100'],
            'lignes.*.produit_id' => ['required', 'integer', 'exists:produits,id'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1'],
            'lignes.*.commentaire' => ['nullable', 'string', 'max:255'],
            'lignes.*.choix' => ['sometimes', 'array', 'max:50'],
            'lignes.*.choix.*.section_id' => ['required', 'integer'],
            'lignes.*.choix.*.produit_id' => ['required', 'integer'],
            'paiements' => ['required', 'array', 'min:1', 'max:10'],
            'paiements.*.mode_de_paiement_id' => [
                'required',
                'integer',
                Rule::exists('modes_de_paiement', 'id')->where('statut', Statut::Actif->value),
            ],
            'paiements.*.montant' => ['required', 'numeric', 'gt:0'],
            'paiements.*.appartement' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ((array) $this->input('paiements', []) as $index => $paiement) {
                $mode = ModeDePaiement::query()->find($paiement['mode_de_paiement_id'] ?? null);

                if ($mode?->exige_appartement && trim((string) ($paiement['appartement'] ?? '')) === '') {
                    $validator->errors()->add(
                        "paiements.{$index}.appartement",
                        "Indiquez l'appartement du client pour un règlement « {$mode->libelle} »."
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lignes.required' => 'Ajoutez au moins un plat.',
            'paiements.required' => 'Indiquez le règlement de la note.',
        ];
    }
}
