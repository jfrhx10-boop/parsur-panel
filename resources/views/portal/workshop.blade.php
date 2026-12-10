@extends('portal.layout')
@section('title', 'Mi taller')
@section('content')
<h1>Mi taller: DLG Reparación de Maquinaria</h1>
<p class="muted small">Las reparaciones que el taller DLG ha hecho a tus máquinas, en un solo sitio junto a tu flota.</p>

<div class="card" style="margin-bottom:14px">
  <h2>Compartir con mi taller</h2>
  @if($c->dlg_share_at)
    <p class="small">Compartes tu flota con DLG desde el {{ $c->dlg_share_at->format('d/m/Y') }}: ven tus máquinas, horas, avisos y recambios comprados en Parsur, y tú ves aquí sus reparaciones.</p>
    <form method="post" action="/portal/taller/compartir">@csrf<input type="hidden" name="on" value="0"><button class="btn">Dejar de compartir</button></form>
  @else
    <p class="small">Si lo activas, tu taller DLG verá tus máquinas, horas, avisos y los recambios que compras en Parsur (así acierta a la primera con las piezas), y tú verás aquí todas sus reparaciones. Puedes quitarlo cuando quieras.</p>
    <form method="post" action="/portal/taller/compartir">@csrf<input type="hidden" name="on" value="1"><button class="btn primary">Sí, compartir con mi taller DLG</button></form>
  @endif
</div>

@if($error)<div class="alert err">{{ $error }}</div>@endif
@if($data && ($data['autorizado'] ?? false))
  <div class="card">
    <h2>Reparaciones</h2>
    @forelse($data['reparaciones'] ?? [] as $r)
      <div style="padding:10px 0;border-bottom:1px solid #eee">
        <div><b>{{ $r['numero'] }}</b> · {{ \Illuminate\Support\Carbon::parse($r['fecha'])->format('d/m/Y') }} @if($r['maquina'])· {{ trim(($r['maquina']['marca'] ?? '').' '.($r['maquina']['modelo'] ?? '')) }}@endif <span class="muted small">· {{ $r['estado'] }}</span></div>
        @if($r['averia'])<div class="small"><b>Avería:</b> {{ $r['averia'] }}</div>@endif
        @if($r['trabajo'])<div class="small"><b>Trabajo hecho:</b> {{ $r['trabajo'] }}</div>@endif
        <div class="small muted">@if($r['horas_maquina'])Máquina a {{ number_format($r['horas_maquina'], 0, ',', '.') }} h · @endif{{ str_replace('.', ',', $r['horas']) }} h de mano de obra @if(!empty($r['material']))· Material: {{ collect($r['material'])->map(fn ($m) => $m['concepto'])->implode(', ') }}@endif</div>
      </div>
    @empty<p class="muted">Todavía no hay reparaciones en el taller.</p>@endforelse
  </div>
@elseif($c->dlg_share_at && ! $error && $data && ! ($data['cliente'] ?? false))
  <div class="card"><p class="muted">El taller no te tiene todavía en sus clientes con tu NIF. Díselo y en cuanto te den de alta verás aquí tus reparaciones.</p></div>
@endif
@endsection
