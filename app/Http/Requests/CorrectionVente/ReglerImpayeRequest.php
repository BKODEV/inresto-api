<?php

declare(strict_types=1);

namespace App\Http\Requests\CorrectionVente;

use App\Http\Requests\Paiement\StorePaiementRequest;
use App\Models\SessionCaisse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Règlement d'un impayé resté dans une session fermée : mêmes règles qu'un
 * paiement au comptoir. Le faire entrer dans une autre session fermée réécrit
 * ses comptes : réservé aux correcteurs.
 */
class ReglerImpayeRequest extends StorePaiementRequest
{
    public function authorize(): bool
    {
        $commande = $this->route('commande');

        return $this->user()->can('reglerImpaye', $commande) || $this->user()->can('corriger', $commande);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'session_caisse_id' => ['nullable', 'integer', 'exists:sessions_caisse,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            $sessionId = $this->input('session_caisse_id');

            if (is_numeric($sessionId)
                && SessionCaisse::query()->find((int) $sessionId)?->estOuverte() === false
                && $this->user()->cannot('corriger', $this->route('commande'))) {
                $validator->errors()->add('session_caisse_id', 'Cette session est fermée : seul un correcteur peut y ajouter un règlement.');
            }
        });
    }
}
