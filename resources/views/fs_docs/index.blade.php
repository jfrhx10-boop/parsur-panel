@extends('layout')
@section('title', \App\Http\Controllers\FsDocsController::TYPES[$type])
@section('content')
<script>
// Cada lista recuerda sus últimos filtros: al volver sin filtros, se abren los que tenías («✕ quitar» los olvida)
(function(){try{var k='fsd:{{ $type }}',u=new URL(location.href),p=u.searchParams;
  if(p.get('limpiar')){localStorage.removeItem(k);p.delete('limpiar');history.replaceState(null,'',u.pathname+(p.toString()?'?'+p:''));return;}
  p.delete('page');p.delete('exportar');var qs=p.toString();
  if(qs){localStorage.setItem(k,qs);}else{var sv=localStorage.getItem(k);if(sv){location.replace(u.pathname+'?'+sv);}}
}catch(e){}})();
</script>
@php $label = \App\Http\Controllers\FsDocsController::TYPES[$type]; $isEntrada = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true); @endphp
<div class="head">
  <div><h1>Pedidos y documentos</h1><div class="muted small">{{ $label }}: {{ number_format($count, 0, ',', '.') }} documentos · {{ eur($sumBase) }} sin IVA @if($year)en {{ $year }}@endif @if($from || $to)· {{ $from ? 'desde el '.\Illuminate\Support\Carbon::parse($from)->format('d/m/Y') : '' }} {{ $to ? 'hasta el '.\Illuminate\Support\Carbon::parse($to)->format('d/m/Y') : '' }}@endif</div></div>
  <div class="row" style="gap:6px;align-items:center">@include('partials_density')<a class="btn ghost sm no-print" href="/documentos/{{ $type }}?{{ http_build_query(collect(request()->query())->except(['page'])->put('exportar', 'excel')->all()) }}" title="Descarga la lista con los filtros y el orden de ahora; se abre en Excel">⬇ Excel</a><button class="btn ghost sm no-print" type="button" onclick="window.print()">🖨 Imprimir lista</button></div>
</div>
@if($type === 'pedido')
  @include('fs_docs._ordertabs')
@else
  @include('fs_docs._tabs')
@endif
@php
  $stList = \App\Models\FsDoc::statuses($type);
  $keepQ = collect(request()->query())->except(['recientes', 'mes', 'tri', 'desde', 'hasta', 'page'])->all();
  $qurl = fn (array $extra) => '/documentos/'.$type.'?'.(http_build_query($keepQ + $extra) ?: 'todos=1'); // nunca sin nada: si no, volverían los filtros recordados
  $mesesN = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
  $hoy = now('Europe/Madrid');
  $rangos = ['Ayer' => [$hoy->copy()->subDay()->toDateString(), $hoy->copy()->subDay()->toDateString()],
    'Mes pasado' => [$hoy->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $hoy->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
    'Este año' => [$hoy->copy()->startOfYear()->toDateString(), $hoy->toDateString()]];
  $anyQuick = $rec !== '' || $mes || $tri || $from || $to;
  $sortOpts = ['numero' => 'Nº', 'fecha' => 'Fecha', 'cliente' => $isEntrada ? 'Cód. proveedor' : 'Cód. cliente', 'nombre' => $isEntrada ? 'Proveedor' : 'Nombre',
    'sunumero' => $type === 'facturarec' ? 'Nº de su factura' : 'Nº de su albarán', 'ref' => 'Su referencia / máquina', 'fop' => 'Forma de pago', 'estado' => 'Estado', 'importe' => 'Total'];
  if (! in_array($type, ['entrada', 'facturarec'], true)) { unset($sortOpts['sunumero']); }
  $keepS = collect(request()->query())->except(['orden', 'dir', 'page'])->all();
  $anyFilter = $q || $from || $to || $year || $ests || $st !== '' || $rec !== '' || $mes || $tri;
@endphp
<div class="fsd">
<aside class="fsd-side no-print">
 <details class="fsd-box" open>
  <summary>Filtros @if($anyFilter)<a class="fsd-clear" href="/documentos/{{ $type }}?limpiar=1">✕ quitar</a>@endif</summary>
  <form method="get" action="/documentos/{{ $type }}">
    @if($q !== '')<input type="hidden" name="q" value="{{ $q }}">@endif
    <div class="fsd-2">
      <div><label for="desde">Desde</label><input id="desde" type="date" name="desde" value="{{ $from }}"></div>
      <div><label for="hasta">Hasta</label><input id="hasta" type="date" name="hasta" value="{{ $to }}"></div>
    </div>
    <label for="anio">Ejercicio</label>
    <select id="anio" name="anio" onchange="this.form.submit()"><option value="">Todos</option>@foreach($years as $y)<option value="{{ $y }}" {{ $year === (int) $y ? 'selected' : '' }}>{{ $y }}</option>@endforeach</select>
    @if($stList)
      <div class="fsd-h">Estado</div>
      @foreach($stList as $sv => $sl)
        <label class="fsd-ck"><input type="checkbox" name="est[]" value="{{ $sv }}" @checked(in_array($sv, $ests, true)) onchange="this.form.submit()"> {{ $sl }} <span class="fsd-n">{{ number_format($stCounts[$sv] ?? 0, 0, ',', '.') }}</span></label>
      @endforeach
      @if($st !== '')<input type="hidden" name="estado" value="{{ $st }}">@endif
    @else
      <label for="estado">Estado</label>
      <select id="estado" name="estado" onchange="this.form.submit()">
        <option value="">Todos</option>
        @if($type === 'presupuesto')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>Pendientes</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Aceptados</option>
        @elseif($type === 'pedido')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>En curso (pendientes de servir)</option><option value="0" {{ $st === '0' ? 'selected' : '' }}>Sin servir nada</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Parcialmente servidos</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Servidos</option>
        @elseif($type === 'pedidoprov')<option value="pendiente" {{ $st === 'pendiente' ? 'selected' : '' }}>Pendientes de recibir</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Recibidos</option>
        @elseif($type === 'albaran')<option value="sinfacturar" {{ $st === 'sinfacturar' ? 'selected' : '' }}>Sin facturar</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Facturados</option>
        @elseif($type === 'entrada')<option value="0" {{ $st === '0' ? 'selected' : '' }}>Pendientes de facturar</option><option value="1" {{ $st === '1' ? 'selected' : '' }}>Facturadas</option>
        @elseif($type === 'factura')<option value="sincobrar" {{ $st === 'sincobrar' ? 'selected' : '' }}>Pendientes de cobro</option><option value="2" {{ $st === '2' ? 'selected' : '' }}>Cobradas</option>
        @endif
      </select>
    @endif
    @if($type === 'factura')
      <div class="fsd-links" style="margin-top:6px">
        @foreach(['' => 'Todas', 'sincobrar' => 'Pendientes de cobro'] as $cv => $cl)
          <a class="{{ $st === (string) $cv ? 'on' : '' }}" href="/documentos/factura?{{ http_build_query(array_filter(['estado' => $cv, 'q' => $q, 'anio' => $year ?: null, 'desde' => $from, 'hasta' => $to], fn ($v) => $v !== null && $v !== '')) }}">{{ $cl }}</a>
        @endforeach
      </div>
    @endif
    @if($sort !== 'fecha' || $dir !== 'desc')<input type="hidden" name="orden" value="{{ $sort }}"><input type="hidden" name="dir" value="{{ $dir }}">@endif
    <button class="btn sm" type="submit" style="width:100%;margin-top:10px">Filtrar</button>
  </form>
 </details>

 <details class="fsd-box" open>
  <summary>Recientes</summary>
  <div class="fsd-links">
    <a class="{{ ! $anyQuick ? 'on' : '' }}" href="{{ $qurl([]) }}">Todos</a>
    <a class="{{ $rec === 'hoy' ? 'on' : '' }}" href="{{ $qurl(['recientes' => 'hoy']) }}">Hoy</a>
    @php $r = $rangos['Ayer']; @endphp<a class="{{ ! $rec && $from === $r[0] && $to === $r[1] ? 'on' : '' }}" href="{{ $qurl(['desde' => $r[0], 'hasta' => $r[1]]) }}">Ayer</a>
    <a class="{{ $rec === 'semana' ? 'on' : '' }}" href="{{ $qurl(['recientes' => 'semana']) }}">Última semana</a>
    <a class="{{ $rec === 'mes' ? 'on' : '' }}" href="{{ $qurl(['recientes' => 'mes']) }}">Último mes</a>
    @foreach(['Mes pasado', 'Este año'] as $rl)@php $r = $rangos[$rl]; @endphp<a class="{{ ! $rec && $from === $r[0] && $to === $r[1] ? 'on' : '' }}" href="{{ $qurl(['desde' => $r[0], 'hasta' => $r[1]]) }}">{{ $rl }}</a>@endforeach
  </div>
  <div class="fsd-h">Meses de {{ $baseYear }}</div>
  <div class="fsd-grid4">@foreach($mesesN as $i => $mn)<a class="{{ $mes === $i + 1 ? 'on' : '' }}" href="{{ $qurl(['mes' => $i + 1]) }}">{{ $mn }}</a>@endforeach</div>
  <div class="fsd-grid4" style="margin-top:4px">@for($t = 1; $t <= 4; $t++)<a class="{{ $tri === $t ? 'on' : '' }}" href="{{ $qurl(['tri' => $t]) }}">{{ $t }}T</a>@endfor</div>
 </details>

 <details class="fsd-box" open>
  <summary>Ordenar por</summary>
  <div class="fsd-links">
  @foreach($sortOpts as $sk => $sl)
    @php $on = $sort === $sk; $nd = $on ? ($dir === 'asc' ? 'desc' : 'asc') : (in_array($sk, ['nombre', 'sunumero', 'ref', 'fop', 'cliente', 'estado'], true) ? 'asc' : 'desc'); @endphp
    <a class="{{ $on ? 'on' : '' }}" href="/documentos/{{ $type }}?{{ http_build_query($keepS + ['orden' => $sk, 'dir' => $nd]) }}" title="Pulsa otra vez para invertir el orden">{{ $sl }} <span class="fsd-ar">{!! $on ? ($dir === 'asc' ? '▲' : '▼') : '' !!}</span></a>
  @endforeach
  </div>
 </details>
</aside>
<div class="fsd-main">
<form class="fsd-search no-print" method="get" action="/documentos/{{ $type }}">
  @foreach(collect(request()->query())->except(['q', 'page', 'limpiar', 'exportar'])->all() as $hk => $hv)
    @foreach((array) $hv as $hvv)<input type="hidden" name="{{ is_array($hv) ? $hk.'[]' : $hk }}" value="{{ $hvv }}">@endforeach
  @endforeach
  <input id="q" type="search" name="q" value="{{ $q }}" placeholder="🔍 Buscar: nº (2026/1764), {{ $isEntrada ? 'proveedor, su albarán' : 'cliente, máquina' }}, referencia o artículo" autocomplete="off">
  <button class="btn" type="submit">Buscar</button>
  @if($q !== '')<a class="btn ghost" href="/documentos/{{ $type }}?{{ http_build_query(collect(request()->query())->except(['q', 'page'])->all()) ?: 'todos=1' }}">✕</a>@endif
</form>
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
</div>
</div>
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
