<?php

declare(strict_types=1);

namespace App\Http\Requests\CommandeClient;

use App\Models\CommandeClient;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Note ou corrige l'appartement du client sur une note encore ouverte.
 *
 * Le serveur le note à la commande, le caissier le complète au moment de
 * régler : l'un ou l'autre suffit. Vide, il efface l'appartement.
 */
class DefinirAppartementRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var CommandeClient $commande */
        $commande = $this->route('commande');

        return $this->user()->can('update', $commande)
            || $this->user()->can('encaisser', $commande);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'appartement' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
