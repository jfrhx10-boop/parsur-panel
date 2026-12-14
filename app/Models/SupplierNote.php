<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Albarán de proveedor subido al panel (PDF o foto) y lo que se ha leído de él. */
class SupplierNote extends Model
{
    protected $guarded = [];

    protected $casts = ['date' => 'date', 'received_at' => 'datetime'];

    /** @return array<int,array<string,mixed>> */
    public function linesArray(): array
    {
        return array_values((array) json_decode((string) $this->lines, true));
    }

    /** Lo leído por la IA y el estado de la lectura (pending | done | error | edited). */
    public function aiArray(): array
    {
        return (array) (json_decode((string) $this->ai, true) ?: []);
    }

    public function aiPending(): bool
    {
        return ($this->aiArray()['status'] ?? '') === 'pending';
    }

    public function supplier(): ?FsSupplier
    {
        return $this->codpro ? FsSupplier::where('codpro', $this->codpro)->first() : null;
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    public function isInvoice(): bool
    {
        return $this->kind === 'factura';
    }

    /** Nombre del documento que se crea en FactuSOL a partir de este. */
    public function docLabel(): string
    {
        return $this->isInvoice() ? 'Factura recibida' : 'Entrada';
    }

    public function stateLabel(): string
    {
        $doc = $this->docLabel();
        if ($this->aiPending()) {
            return 'Leyendo con IA…';
        }
        if ($this->pendingRead()) {
            return 'Llegó por correo · leyendo…';
        }
        if ($this->entry_code && $this->received_at) {
            return $doc.' '.$this->entry_code.' · recepción confirmada';
        }
        if ($this->entry_code) {
            return $doc.' '.$this->entry_code.' creada';
        }

        return $this->received_at ? 'Recepción confirmada' : 'Por revisar';
    }

    /** Importe del documento: base (sin IVA) y total con IVA tal como los leyó la IA; si no, la suma de las líneas como base. */
    public function amounts(): array
    {
        $ai = $this->aiArray();
        $done = ($ai['status'] ?? '') === 'done';
        $sum = 0.0;
        foreach ($this->linesArray() as $l) {
            $sum += (float) ($l['qty'] ?? 0) * (float) ($l['cost'] ?? 0);
        }
        $base = $done && isset($ai['base']) && $ai['base'] !== null ? (float) $ai['base'] : ($sum > 0 ? round($sum, 2) : null);
        $total = $done && isset($ai['total']) && $ai['total'] !== null ? (float) $ai['total'] : null;

        return ['base' => $base, 'total' => $total];
    }

    /** Llegó por correo (Zapier) y todavía no se ha leído: lo lee el navegador al abrir la lista. */
    public function pendingRead(): bool
    {
        return $this->how === 'correo';
    }
}
