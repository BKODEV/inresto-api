<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Crée toutes les permissions de l'application à partir de la source unique
 * {@see PermissionCatalog}. Idempotent : relançable sans duplication.
 *
 * Tourne à chaque déploiement. Le super-admin, s'il existe, reçoit toutes les
 * permissions (y compris les nouvelles) ; les autres rôles se règlent depuis
 * l'écran Rôles.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionCatalog::allPermissionNames() as $name) {
            Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => 'api',
            ]);
        }

        Role::query()
            ->where('name', Role::SUPER_ADMIN)
            ->where('guard_name', 'api')
            ->first()
            ?->syncPermissions(Permission::query()->where('guard_name', 'api')->get());
    }
}
