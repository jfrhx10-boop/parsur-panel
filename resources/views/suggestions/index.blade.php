@extends('layout')
@section('title', 'Sugerencias')
@section('content')
<div class="row" style="justify-content:space-between;align-items:center">
  <h1 style="margin:0">Sugerencias a Claude</h1>
  <span class="small muted">Se escriben con el botón «💡 Sugerencia» de cada sección.</span>
</div>
@unless($connected)
  <div class="alert err mt">Falta conectar GitHub en <a href="/ajustes">Ajustes</a>: hasta entonces las sugerencias se guardan aquí pero no le llegan a Claude solas.</div>
@endunless
<div class="card mt" style="padding:0">
  <table class="tbl">
    <thead><tr><th style="width:110px">Fecha</th><th style="width:190px">Sección</th><th>Sugerencia y respuesta</th><th style="width:130px">Estado</th></tr></thead>
    <tbody>
    @forelse($items as $s)
      <tr>
        <td class="small">{{ $s->created_at->timezone('Europe/Madrid')->format('d/m/y H:i') }}<br><span class="muted">{{ \Illuminate\Support\Str::before(($s->user?->name ?? '').' ', ' ') }}</span></td>
        <td class="small">@if($s->url)<a href="{{ $s->url }}">{{ $s->section }}</a>@else{{ $s->section }}@endif</td>
        <td>
          <div style="white-space:pre-wrap">{{ $s->body }}</div>
          @if($s->reply)
            <div class="small" style="margin-top:8px;padding:8px 10px;border-left:3px solid #e0b100;background:#fffbea;border-radius:6px;white-space:pre-wrap"><b>Claude{{ $s->replied_at ? ' · '.$s->replied_at->timezone('Europe/Madrid')->format('d/m H:i') : '' }}:</b> {{ $s->reply }}</div>
          @endif
          @if(in_array($s->status, ['pregunta', 'hecha', 'descartada']) && $s->gh_issue)
            <details style="margin-top:6px"><summary class="small">{{ $s->status === 'pregunta' ? 'Contestar a Claude' : 'No está bien / añadir algo' }}</summary>
              <form method="post" action="/sugerencias/{{ $s->id }}/responder" style="margin-top:6px">@csrf
                <textarea name="body" rows="3" maxlength="5000" required style="width:100%;box-sizing:border-box"></textarea>
                <button class="btn sm y" type="submit" style="margin-top:6px">Enviar</button>
              </form>
            </details>
          @endif
        </td>
        <td><span class="badge {{ $s->statusClass() }}">{{ $s->statusLabel() }}</span>@if(! $s->gh_issue)<br><span class="small muted">sin enviar</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted" style="padding:14px">Todavía no hay sugerencias.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
