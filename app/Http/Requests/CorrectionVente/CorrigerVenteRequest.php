<?php

declare(strict_types=1);

namespace App\Http\Requests\CorrectionVente;

use App\Models\ModeDePaiement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * L'état voulu d'une vente passée : toutes ses lignes et tous ses paiements.
 * Aucun paiement = la note devient un impayé.
 */
class CorrigerVenteRequest extends FormRequest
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
        return [
            'motif' => ['required', 'string', 'max:1000'],
            'appartement' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lignes' => ['required', 'array', 'min:1', 'max:100'],
            'lignes.*.id' => ['nullable', 'integer'],
            'lignes.*.produit_id' => ['required', 'integer', 'exists:produits,id'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1'],
            'lignes.*.prix_unitaire' => ['required', 'numeric', 'min:0'],
            'paiements' => ['present', 'array', 'max:20'],
            'paiements.*.id' => ['nullable', 'integer'],
            // Un mode désactivé depuis reste permis : il a pu servir à l'époque.
            'paiements.*.mode_de_paiement_id' => ['required', 'integer', 'exists:modes_de_paiement,id'],
            'paiements.*.montant' => ['required', 'numeric', 'gt:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $appartement = $this->has('appartement')
                ? $this->input('appartement')
                : $this->route('commande')->appartement_nom;

            if (trim((string) $appartement) !== '') {
                return;
            }

            $modes = collect((array) $this->input('paiements', []))->pluck('mode_de_paiement_id')->filter(fn ($id): bool => is_numeric($id));

            if (ModeDePaiement::query()->whereIn('id', $modes)->where('exige_appartement', true)->exists()) {
                $validator->errors()->add('appartement', "Indiquez l'appartement du client pour un règlement par l'hébergement.");
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'motif.required' => 'Indiquez pourquoi cette vente est corrigée.',
            'lignes.required' => 'Une vente garde au moins un article. Pour tout retirer, annulez la vente.',
            'paiements.*.montant.gt' => 'Le montant d\'un paiement doit être supérieur à zéro.',
        ];
    }
}
