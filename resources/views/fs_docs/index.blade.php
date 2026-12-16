@extends('layout')
@section('title', \App\Http\Controllers\FsDocsController::TYPES[$type])
@section('content')
@php $label = \App\Http\Controllers\FsDocsController::TYPES[$type]; $isEntrada = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true); @endphp
<div class="head">
  <div><h1>Pedidos y documentos</h1><div class="muted small">{{ $label }}: {{ number_format($count, 0, ',', '.') }} documentos · {{ eur($sumBase) }} sin IVA @if($year)en {{ $year }}@endif @if($from || $to)· {{ $from ? 'desde el '.\Illuminate\Support\Carbon::parse($from)->format('d/m/Y') : '' }} {{ $to ? 'hasta el '.\Illuminate\Support\Carbon::parse($to)->format('d/m/Y') : '' }}@endif</div></div>
  <div class="row" style="gap:6px;align-items:center">@include('partials_density')<button class="btn ghost sm no-print" type="button" onclick="window.print()">🖨 Imprimir lista</button></div>
</div>
@if($type === 'pedido')
  @include('fs_docs._ordertabs')
@else
  @include('fs_docs._tabs')
@endif
@if($type === 'albaran' && auth()->user()->canSeeSales())
  @php $mine = \App\Models\PanelAlbaran::whereNull('removed_at')->orderByDesc('id')->limit(8)->get(); @endphp
  @if($mine->isNotEmpty())
  <div class="card" style="margin-bottom:12px"><div class="small muted" style="margin-bottom:6px">Albaranes creados desde el panel (por si hay que deshacer alguno):</div>
    @foreach($mine as $pa)
    <form method="post" action="/albaranes-panel/{{ $pa->id }}/quitar" style="display:inline-block;margin:2px 8px 2px 0" onsubmit="return confirm('Se borra el albarán {{ $pa->albaran_code }} de FactuSOL. ¿Seguir?')">@csrf Albarán <b>{{ $pa->albaran_code }}</b> · {{ eur($pa->total) }} <button class="btn ghost sm" type="submit">Quitar</button></form>
    @endforeach
  </div>
  @endif
@endif

@if(in_array($type, ['entrada', 'factura'], true))
  @php $chips = $type === 'entrada' ? ['' => 'Todas', '0' => 'Pendientes de facturar', '1' => 'Facturadas'] : ['' => 'Todas', 'sincobrar' => 'Pendientes de cobro', '2' => 'Cobradas']; @endphp
  <div class="row" style="gap:6px;margin-bottom:10px">
    @foreach($chips as $cv => $cl)
      <a class="btn sm {{ $st === (string) $cv ? '' : 'ghost' }}" href="/documentos/{{ $type }}?{{ http_build_query(array_filter(['estado' => $cv, 'q' => $q, 'anio' => $year ?: null, 'desde' => $from, 'hasta' => $to], fn ($v) => $v !== null && $v !== '')) }}">{{ $cl }}</a>
    @endforeach
  </div>
@endif
<form class="card row" method="get" action="/documentos/{{ $type }}" style="margin-bottom:14px">
  <div style="flex:3 1 240px"><label for="q">Buscar</label><input id="q" type="search" name="q" value="{{ $q }}" placeholder="Nº (2026/1764), {{ $isEntrada ? 'proveedor, su albarán' : 'cliente, máquina' }}, referencia o artículo"></div>
  <div style="flex:0 1 150px"><label for="desde">Desde</label><input id="desde" type="date" name="desde" value="{{ $from }}"></div>
  <div style="flex:0 1 150px"><label for="hasta">Hasta</label><input id="hasta" type="date" name="hasta" value="{{ $to }}"></div>
  <div style="flex:0 1 120px"><label for="anio">Ejercicio</label><select id="anio" name="anio"><option value="">Todos</option>@foreach($years as $y)<option value="{{ $y }}" {{ $year === (int) $y ? 'selected' : '' }}>{{ $y }}</option>@endforeach</select></div>
  @php $stList = \App\Models\FsDoc::statuses($type); @endphp
  @if(! $stList)
  <div style="flex:0 1 180px"><label for="estado">Estado</label>
    <select id="estado" name="estado">
      <option value="">Todos</option>
      @if($type === 'presupuesto')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>Pendientes</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Aceptados</option>
      @elseif($type === 'pedido')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>En curso (pendientes de servir)</option><option value="0" {{ $st === '0' ? 'selected' : '' }}>Sin servir nada</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Parcialmente servidos</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Servidos</option>
      @elseif($type === 'pedidoprov')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>Pendientes de recibir</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Recibidos</option>
      @elseif($type === 'albaran')<option value="sinfacturar" {{ $st === 'sinfacturar' ? 'selected' : '' }}>Sin facturar</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Facturados</option>
      @elseif($type === 'entrada')<option value="0" {{ $st === '0' ? 'selected' : '' }}>Pendientes de facturar</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Facturadas</option>
      @elseif($type === 'factura')<option value="sincobrar" {{ $st === 'sincobrar' ? 'selected' : '' }}>Pendientes de cobro</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Cobradas</option>
      @endif
    </select>
  </div>
  @elseif($st !== '')<input type="hidden" name="estado" value="{{ $st }}">
  @endif
  @if($stList)
  <div style="flex:1 1 100%;display:flex;flex-wrap:wrap;gap:4px 14px;align-items:center" class="small">
    <span class="muted">Estados:</span>
    @foreach($stList as $sv => $sl)
      <label style="display:inline-flex;align-items:center;gap:5px;margin:0;font-weight:600;cursor:pointer"><input type="checkbox" name="est[]" value="{{ $sv }}" @checked(in_array($sv, $ests, true)) onchange="this.form.submit()" style="width:16px;height:16px"> {{ $sl }}</label>
    @endforeach
    @if($ests)<a class="muted" href="/documentos/{{ $type }}?{{ http_build_query(collect(request()->query())->except(['est', 'page'])->all()) }}">✕ todos los estados</a>@endif
  </div>
  @endif
  @if($sort !== 'fecha' || $dir !== 'desc')<input type="hidden" name="orden" value="{{ $sort }}"><input type="hidden" name="dir" value="{{ $dir }}">@endif
  <button class="btn" type="submit">Filtrar</button>
</form>
@php
  // Atajos de FactuSOL: Recientes, meses (Ene…Dic) y trimestres (1T…4T) del ejercicio elegido (o del actual)
  $keepQ = collect(request()->query())->except(['recientes', 'mes', 'tri', 'desde', 'hasta', 'page'])->all();
  $qurl = fn (array $extra) => '/documentos/'.$type.'?'.http_build_query($keepQ + $extra);
  $mesesN = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
@endphp
@php
  $hoy = now('Europe/Madrid');
  $rangos = ['Ayer' => [$hoy->copy()->subDay()->toDateString(), $hoy->copy()->subDay()->toDateString()],
    'Mes pasado' => [$hoy->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $hoy->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
    'Este año' => [$hoy->copy()->startOfYear()->toDateString(), $hoy->toDateString()]];
  $anyQuick = $rec !== '' || $mes || $tri || $from || $to;
@endphp
<div class="card no-print qk">
  <span class="qk-l">Recientes</span>
  <a class="btn sm {{ ! $anyQuick ? '' : 'ghost' }}" href="{{ $qurl([]) }}">Todos</a>
  @foreach(['hoy' => 'Hoy', 'semana' => 'Última semana', 'mes' => 'Último mes'] as $rk => $rl)
    <a class="btn sm {{ $rec === $rk ? '' : 'ghost' }}" href="{{ $qurl(['recientes' => $rk]) }}">{{ $rl }}</a>
    @if($rk === 'hoy')@php $r = $rangos['Ayer']; @endphp<a class="btn sm {{ ! $rec && $from === $r[0] && $to === $r[1] ? '' : 'ghost' }}" href="{{ $qurl(['desde' => $r[0], 'hasta' => $r[1]]) }}">Ayer</a>@endif
  @endforeach
  @foreach(['Mes pasado', 'Este año'] as $rl)@php $r = $rangos[$rl]; @endphp<a class="btn sm {{ ! $rec && $from === $r[0] && $to === $r[1] ? '' : 'ghost' }}" href="{{ $qurl(['desde' => $r[0], 'hasta' => $r[1]]) }}">{{ $rl }}</a>@endforeach
  <span class="qk-sep"></span>
  <span class="qk-l">{{ $baseYear }}</span>
  @foreach($mesesN as $i => $mn)<a class="btn sm qk-m {{ $mes === $i + 1 ? '' : 'ghost' }}" href="{{ $qurl(['mes' => $i + 1]) }}">{{ $mn }}</a>@endforeach
  <span class="qk-sep"></span>
  @for($t = 1; $t <= 4; $t++)<a class="btn sm qk-m {{ $tri === $t ? '' : 'ghost' }}" href="{{ $qurl(['tri' => $t]) }}">{{ $t }}T</a>@endfor
</div>

@php
  $sortOpts = ['numero' => 'Nº', 'fecha' => 'Fecha', 'cliente' => $isEntrada ? 'Cód. proveedor' : 'Cód. cliente', 'nombre' => $isEntrada ? 'Proveedor' : 'Nombre',
    'sunumero' => $type === 'facturarec' ? 'Nº de su factura' : 'Nº de su albarán', 'ref' => 'Su referencia / máquina', 'fop' => 'Forma de pago', 'estado' => 'Estado', 'importe' => 'Total'];
  if (! in_array($type, ['entrada', 'facturarec'], true)) { unset($sortOpts['sunumero']); }
  $keepS = collect(request()->query())->except(['orden', 'dir', 'page'])->all();
@endphp
<div class="row no-print" style="gap:6px;align-items:center;margin-bottom:10px;flex-wrap:wrap">
  <span class="small muted">Ordenar por:</span>
  @foreach($sortOpts as $sk => $sl)
    @php $on = $sort === $sk; $nd = $on ? ($dir === 'asc' ? 'desc' : 'asc') : (in_array($sk, ['nombre', 'sunumero', 'ref', 'fop', 'cliente', 'estado'], true) ? 'asc' : 'desc'); @endphp
    <a class="btn sm {{ $on ? '' : 'ghost' }}" href="/documentos/{{ $type }}?{{ http_build_query($keepS + ['orden' => $sk, 'dir' => $nd]) }}" title="Pulsa otra vez para invertir el orden">{{ $sl }} {!! $on ? ($dir === 'asc' ? '▲' : '▼') : '<span style="opacity:.35">▲▼</span>' !!}</a>
  @endforeach
</div>
@if($type === 'entrada' && auth()->user()?->canSeeSales())
<form id="facbar" class="card" method="post" action="/entradas/facturar" style="display:none;position:sticky;top:8px;z-index:20;margin-bottom:12px;border:2px solid var(--brand, #f5b800)">@csrf
  <div class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
    <div style="flex:2 1 260px"><b>Pasar a factura recibida</b><div class="small" id="facinfo"></div><div class="small" id="facwarn" style="color:#b00020"></div></div>
    <div style="flex:1 1 150px"><label for="fac_no">Nº de su factura</label><input id="fac_no" name="their_no" maxlength="20" required value="{{ old('their_no') }}"></div>
    <div style="flex:1 1 140px"><label for="fac_date">Fecha factura</label><input id="fac_date" type="date" name="date" required value="{{ old('date', now('Europe/Madrid')->format('Y-m-d')) }}"></div>
    <div id="facin"></div>
    <button class="btn" id="facbtn" type="submit">Crear factura</button>
    <button class="btn ghost" type="button" onclick="document.querySelectorAll('.fac-sel:checked').forEach(c=>c.checked=false);facSelChanged()">Quitar marcas</button>
  </div>
  <p class="small muted" style="margin:6px 0 0">Como «Facturar entradas» de FactuSOL: las líneas se copian de las entradas, que quedan facturadas. El stock no se vuelve a sumar.</p>
</form>
<script>
function facSelChanged(){
  const cs=[...document.querySelectorAll('.fac-sel:checked')], bar=document.getElementById('facbar');
  bar.style.display=cs.length?'block':'none'; if(!cs.length) return;
  const pros=new Set(cs.map(c=>c.dataset.pro)), tot=cs.reduce((a,c)=>a+parseFloat(c.dataset.tot||0),0);
  document.getElementById('facinfo').textContent=cs.length+(cs.length===1?' entrada':' entradas')+' ('+cs.map(c=>c.dataset.n+(c.dataset.su?' · '+c.dataset.su:'')).join(', ')+') · total '+tot.toLocaleString('es-ES',{style:'currency',currency:'EUR'})+' con IVA';
  document.getElementById('facwarn').textContent=pros.size>1?'Has marcado entradas de proveedores distintos: una factura solo puede llevar entradas de un proveedor.':'';
  document.getElementById('facbtn').disabled=pros.size>1;
  document.getElementById('facin').innerHTML=cs.map(c=>'<input type="hidden" name="entradas[]" value="'+c.value+'">').join('');
}
document.getElementById('facbar').addEventListener('submit',e=>{const n=document.querySelectorAll('.fac-sel:checked').length;if(!confirm('¿Crear en FactuSOL la factura recibida '+document.getElementById('fac_no').value+' con '+n+(n===1?' entrada':' entradas')+'?'))e.preventDefault();});
</script>
@endif
<div class="card">
  @if($docs->isEmpty())<p class="muted" style="margin:0">Nada con ese filtro. Si es la primera vez, sincroniza los documentos desde Ajustes.</p>
  @else
  <div class="docs{{ $type === 'pedido' ? ' docs-op' : '' }}">
    @foreach($docs as $d)
      @php $p = $parties[$isEntrada ? $d->codpro : $d->codcli] ?? null; @endphp
      @if($type === 'pedido' && $d->status !== 4)
        @include('fs_docs._order', ['d' => $d, 'p' => $progress[$d->id], 'party' => $p, 'partyUrl' => $p ? '/clientes/'.$p->id : null, 'hideParty' => false])
      @else
        @include('fs_docs._row', ['d' => $d, 'party' => $p, 'partyUrl' => $p ? ($isEntrada ? '/proveedores-factusol/'.$p->id : '/clientes/'.$p->id) : null, 'facSel' => $type === 'entrada' && auth()->user()?->canSeeSales()])
      @endif
    @endforeach
  </div>
  @endif
</div>
@if($docs->hasPages())
  <div class="pager">
    @if(!$docs->onFirstPage())<a class="btn ghost sm" href="{{ $docs->previousPageUrl() }}">← Anteriores</a>@endif
    <span class="muted small" style="align-self:center">Página {{ $docs->currentPage() }} de {{ $docs->lastPage() }}</span>
    @if($docs->hasMorePages())<a class="btn ghost sm" href="{{ $docs->nextPageUrl() }}">Siguientes →</a>@endif
  </div>
@endif
@if($type === 'factura')
<script>
// Fecha y medio del cobro de las facturas cobradas (se leen de FactuSOL después de pintar la lista)
(function(){
  var els=[].slice.call(document.querySelectorAll('[data-cobro]'));if(!els.length)return;
  var keys=els.map(function(e){return e.getAttribute('data-cobro');});
  fetch('/documentos/factura/cobros?c='+encodeURIComponent(keys.join(',')),{headers:{Accept:'application/json'}}).then(function(r){return r.json();}).then(function(j){
    if(j.error)return;
    els.forEach(function(e){var c=j[e.getAttribute('data-cobro')];if(!c)return;
      var m=' · '+c.medio+(c.veces>1?' ('+c.veces+' cobros)':'');e.textContent='';
      [['cb-l','Cobrada el '],['cb-f',c.fecha],['cb-m',' · '+c.medio+(c.veces>1?' ('+c.veces+')':'')]].forEach(function(x){var s=document.createElement('span');s.className=x[0];s.textContent=x[1];e.appendChild(s);});
      e.title='Cobrada el '+c.fecha+m;});
  }).catch(function(){});
})();
</script>
@endif
<div id="fsnew" class="toast" hidden style="cursor:pointer;right:auto;left:18px"><b>FactuSOL tiene cambios nuevos</b><div class="small">Pulsa para actualizar la lista</div></div>
<script>
(function(){
  // La consulta a FactuSOL va por detrás: si trae cambios, se avisa (y se recarga sola si no has tocado nada)
  var n=0,touched=false,box=document.getElementById('fsnew');
  ['click','keydown','scroll'].forEach(function(ev){window.addEventListener(ev,function(){touched=true;},{once:true,passive:true});});
  box.addEventListener('click',function(){location.reload();});
  var tm=setInterval(function(){
    if(++n>10){clearInterval(tm);return;}
    fetch('/documentos/{{ $type }}/cambios?m={{ $mark }}',{headers:{Accept:'application/json'}}).then(function(r){return r.json();}).then(function(j){
      if(!j.changed)return;clearInterval(tm);
      if(!touched){location.reload();}else{box.hidden=false;}
    }).catch(function(){});
  },3000);
})();
</script>
@endsection
