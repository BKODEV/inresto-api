<?php

declare(strict_types=1);

namespace App\Http\Requests\MatierePremiere;

use App\Enums\Statut;
use App\Models\MatierePremiere;
use App\Services\ChangementUniteMatiereService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateMatierePremiereRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('matiere_premiere'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'categorie_id' => ['sometimes', 'integer', 'exists:categories_matiere_premiere,id'],
            'unite_de_mesure_id' => ['sometimes', 'integer', 'exists:unites_de_mesure,id'],
            'libelle' => ['sometimes', 'string', 'max:255'],
            'seuil_alerte_stock' => ['nullable', 'numeric', 'min:0'],
            'gestion_peremption' => ['boolean'],
            'statut' => ['sometimes', Rule::enum(Statut::class)],
        ];
    }

    /**
     * Verrou : une matière déjà utilisée ne change d'unité qu'avec un facteur de
     * conversion (route dédiée), sinon stock, PMP et fiches deviendraient faux.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var MatierePremiere $matiere */
            $matiere = $this->route('matiere_premiere');

            if (! $this->filled('unite_de_mesure_id') || (int) $this->input('unite_de_mesure_id') === $matiere->unite_de_mesure_id) {
                return;
            }

            $usages = app(ChangementUniteMatiereService::class)->usages($matiere);

            if ($usages !== []) {
                $validator->errors()->add(
                    'unite_de_mesure_id',
                    'Cette matière est déjà utilisée ('.implode(', ', $usages).") : changez son unité avec « Changer l'unité », qui convertit ces données.",
                );
            }
        });
    }
}
