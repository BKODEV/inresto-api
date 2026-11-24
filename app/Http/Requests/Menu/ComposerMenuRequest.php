<?php

declare(strict_types=1);

namespace App\Http\Requests\Menu;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ComposerMenuRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('produit'));
    }

    /**
     * Composition complète du menu. Pas d'`ordre` au contrat : il vient de la
     * position dans le tableau, pour les sections comme pour les produits.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sections' => ['present', 'array', 'max:10'],
            'sections.*.id' => ['nullable', 'integer'],
            'sections.*.libelle' => ['required', 'string', 'max:100'],
            'sections.*.nombre_choix' => ['required', 'integer', 'min:1', 'max:10'],
            'sections.*.produits' => ['required', 'array', 'min:1', 'max:50'],
            'sections.*.produits.*.produit_id' => [
                'required',
                'integer',
                Rule::exists('produits', 'id')->whereNull('deleted_at'),
            ],
            'sections.*.produits.*.supplement' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ];
    }

    /**
     * Un produit n'est proposé qu'une fois par section ; il peut en revanche
     * figurer dans deux sections.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ((array) $this->input('sections', []) as $i => $section) {
                $ids = array_column((array) ($section['produits'] ?? []), 'produit_id');
                if (count($ids) !== count(array_unique($ids))) {
                    $validator->errors()->add("sections.{$i}.produits", 'Un produit ne peut être proposé qu\'une fois dans une même section.');
                }
            }
        });
    }
}
