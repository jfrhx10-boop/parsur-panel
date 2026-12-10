<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;

/** Lo que el taller DLG tiene de un cliente de Parsur Flota (reparaciones), por su NIF. */
class DlgWorkshop
{
    /** ¿Es cliente del taller DLG? Se guarda un día para no preguntar en cada página. */
    public static function isClient(Customer $c): bool
    {
        if (! $c->nif) {
            return false;
        }

        return (bool) Cache::remember('dlg_cli_'.$c->id, 86400, function () use ($c) {
            try {
                return (bool) (FlotaLink::call('/api/flota/reparaciones', ['nif' => $c->nif, 'autorizado' => false], 3)['cliente'] ?? false);
            } catch (\Throwable) {
                return 0; // sin respuesta: se vuelve a preguntar mañana
            }
        });
    }

    public static function repairs(Customer $c): array
    {
        return FlotaLink::call('/api/flota/reparaciones', ['nif' => (string) $c->nif, 'autorizado' => (bool) $c->dlg_share_at], 20);
    }
}
