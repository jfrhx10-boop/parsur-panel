<?php

namespace App\Services;

use App\Http\Controllers\FlotaApiController;
use App\Models\FsDoc;
use App\Models\Setting;

/**
 * Cuando se saca en FactuSOL un albarán al taller DLG, su panel avisa:
 * «Ya puedes recoger tu pedido en Recambios Parsur». Solo albaranes recientes (de los últimos 3 días)
 * y con sus líneas ya sincronizadas; cada uno se avisa una sola vez.
 */
class DlgPickupNotice
{
    public static function run(): string
    {
        $nif = (string) Setting::get('dlg_nif', 'B44671584');
        $c = FlotaApiController::findByNif($nif);
        if (! $c || ! $c->codcli) {
            return 'DLG no encontrado';
        }
        $docs = FsDoc::query()->where('type', 'albaran')->where('codcli', $c->codcli)->whereNull('dlg_notified_at')
            ->where('date', '>=', now()->subDays(3)->toDateString())->where('lines_count', '>', 0)->with('lines')->orderBy('code')->limit(10)->get();
        $n = 0;
        foreach ($docs as $d) {
            try {
                $r = FlotaLink::call('/api/flota/recoger', [
                    'numero' => $d->number(), 'fecha' => $d->date?->toDateString(), 'referencia' => $d->ref, 'total' => (float) $d->total,
                    'lineas' => $d->lines->reject(fn ($l) => \App\Http\Controllers\FlotaApiController::internalLine($l->description))->map(fn ($l) => ['ref' => null, 'descripcion' => $l->description, 'cantidad' => (float) $l->qty, 'precio' => (float) $l->price, 'dto' => (float) $l->discount, 'importe' => (float) $l->total])->values(),
                ], 15);
                if ($r['ok'] ?? false) {
                    $d->forceFill(['dlg_notified_at' => now()])->save();
                    $n++;
                }
            } catch (\Throwable) {
                break; // DLG no responde: se reintenta en la siguiente pasada
            }
        }

        return $n ? "avisados {$n} albaranes a DLG" : 'sin albaranes nuevos para DLG';
    }
}
