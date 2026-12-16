<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FsDoc extends Model
{
    protected $guarded = [];

    protected $casts = ['date' => 'date', 'synced_at' => 'datetime'];

    public function machine(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(FsDocLine::class, 'doc_id')->orderBy('pos');
    }

    public function typeLabel(): string
    {
        return ['pedido' => 'Pedido', 'albaran' => 'Albarán', 'factura' => 'Factura', 'entrada' => 'Entrada', 'facturarec' => 'Factura recibida', 'presupuesto' => 'Presupuesto', 'pedidoprov' => 'Pedido a proveedor'][$this->type] ?? $this->type;
    }

    /** Estados de cada tipo de documento con su texto (los códigos son los de FactuSOL). */
    public static function statuses(string $type): array
    {
        $map = [
            'pedido' => [0 => 'Pendiente', 1 => 'Parcial', 2 => 'Servido', 3 => 'En almacén', 4 => 'Anulado'],
            'albaran' => [0 => 'Sin facturar', 1 => 'Facturado'],
            'factura' => [0 => 'Pendiente de cobro', 1 => 'Cobro parcial', 2 => 'Cobrada'],
            'entrada' => [0 => 'Pendiente de facturar', 1 => 'Facturada'],
            'facturarec' => [0 => 'Pendiente de pago', 1 => 'Pago parcial', 2 => 'Pagada'],
            'presupuesto' => [0 => 'Pendiente', 1 => 'Aceptado', 2 => 'Rechazado'],
            'pedidoprov' => [0 => 'Pendiente de recibir', 1 => 'Recibido en parte', 2 => 'Recibido'],
        ];

        return $map[$type] ?? [];
    }

    /** Texto del estado según el tipo (los códigos son los de FactuSOL). */
    public function statusLabel(): string
    {
        return self::statuses($this->type)[$this->status] ?? 'Estado '.$this->status;
    }

    /** Nombre de la forma de pago del documento (tabla de formas de pago de FactuSOL). */
    public function fopName(): ?string
    {
        if (! $this->fop) {
            return null;
        }
        static $map = null;
        $map ??= \Illuminate\Support\Facades\DB::table('payment_terms')->pluck('name', 'code')->all();

        return $map[$this->fop] ?? null;
    }

    public function statusClass(): string
    {
        return match (true) {
            $this->type === 'pedido' && $this->status === 2, $this->type === 'albaran' && $this->status === 1, $this->type === 'factura' && $this->status === 2, $this->type === 'facturarec' && $this->status === 2, $this->type === 'pedidoprov' && $this->status === 2 => 'ok',
            $this->type === 'pedido' && $this->status === 4 => 'bad',
            $this->type === 'entrada' && $this->status === 1 => 'ok',
            $this->type === 'presupuesto' && $this->status === 1 => 'ok',
            $this->type === 'presupuesto' && $this->status === 2 => 'bad',
            default => 'warn',
        };
    }

    /** Teléfono apuntado en el nombre cuando el presupuesto es de un cliente sin ficha ("661 94 52 23 JOSE"). */
    public function phoneInName(): ?string
    {
        if (preg_match('/(\d[\d\s]{7,}\d)/', (string) $this->customer_name, $m)) {
            $t = preg_replace('/\D+/', '', $m[1]);

            return strlen($t) >= 9 ? $t : null;
        }

        return null;
    }

    public function number(): string
    {
        return $this->year.'/'.$this->code;
    }
}
