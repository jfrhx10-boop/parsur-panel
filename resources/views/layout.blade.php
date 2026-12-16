<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="build" content="{{ trim((string) @file_get_contents(resource_path('build.txt'))) }}">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1F1F1F">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" type="image/png" href="/img/favicon.png">
<link rel="apple-touch-icon" href="/img/icon-192.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Parsur">
<title>@yield('title', 'Panel') · Parsur</title>
<script>try{if(localStorage.getItem('dense')!=='0')document.documentElement.classList.add('dense')}catch(e){document.documentElement.classList.add('dense')}function psDense(){var on=document.documentElement.classList.toggle('dense');try{localStorage.setItem('dense',on?'1':'0')}catch(e){}}</script>
<meta name="csrf-token" content="{{ csrf_token() }}">
<link rel="stylesheet" href="{{ asset('css/panel.css') }}?v={{ substr(md5((string) @file_get_contents(resource_path('build.txt'))), 0, 8) }}">
</head>
<body>
@auth
<header class="top">
  <div class="top-in">
    <a class="brand" href="/" title="Recambios Parsur · Panel"><img src="/img/logo-dark.png" alt="Parsur"><span>Panel</span></a>
@php
  $u = auth()->user(); $sales = $u->canSeeSales(); $admin = $u->isAdmin();
  $isOn = fn (array $pats) => collect($pats)->contains(fn ($p) => request()->is($p));
  $groups = [
    ['Comercial', ['clientes*', 'presupuestos*', 'documentos/presupuesto*', 'documentos/pedido', 'pedidos*', 'pedidos-portal*', 'documentos/albaran*', 'pendientes*', 'mensajes*', 'nuevo/*', 'buscar*'], array_filter([
      ['/clientes', 'Clientes', 'clientes*', 'users'],
      ['/presupuestos', 'Presupuestos', 'presupuestos*', 'doc-presupuesto'],
      ['/documentos/pedido', 'Pedidos', 'documentos/pedido|pedidos*|pedidos-portal*', 'doc-pedido'],
      ['/documentos/albaran', 'Albaranes', 'documentos/albaran*', 'doc-albaran'],
      ['/mensajes', 'Mensajes', 'mensajes*', 'mail'],
    ])],
    ['Seguimiento', ['parsur-flota*', 'recompra*', 'mantenimientos*', 'productos*'], array_filter([
      ['/parsur-flota', 'Parsur Flota', 'parsur-flota*', 'truck', 'clientes'],
      ['/recompra', 'Recompra', 'recompra*', 'refresh', 'de filtros'],
      ['/mantenimientos', 'Mantenim.', 'mantenimientos*', 'gear', 'próximos'],
      ['/productos', 'Productos', 'productos*', 'box', 'web'],
    ])],
    ['Almacén', ['articulos*', 'manuales*', 'llegadas*', 'albaranes-proveedor*', 'nueva-entrada*', 'documentos/entrada*', 'documentos/facturarec*', 'documentos/pedidoprov*', 'proveedores*', 'reposicion*'], array_filter([
      ['/articulos', 'Artículos', 'articulos*', 'piezas'],
      ['/manuales', 'Manuales', 'manuales*', 'book', 'y catálogos'],
      ['/llegadas', 'Recepción', 'llegadas*', 'truck', 'de mercancía'],
      ['/albaranes-proveedor', 'Subir albarán', 'albaranes-proveedor*', 'doc-albaran', 'o factura de proveedor'],
      $sales ? ['/reposicion', 'Reposición', 'reposicion*', 'refresh', 'qué pedir'] : null,
      $sales ? ['/documentos/pedidoprov', 'Pedidos', 'documentos/pedidoprov*', 'doc-pedido', 'a proveedor'] : null,
      $sales ? ['/documentos/entrada', 'Entradas', 'documentos/entrada*|nueva-entrada*', 'doc-entrada', 'de proveedor'] : null,
      $sales ? ['/documentos/facturarec', 'Facturas recibidas', 'documentos/facturarec*', 'doc-factura', 'también entradas'] : null,
      $sales ? ['/proveedores-factusol', 'Proveedores', 'proveedores*', 'truck'] : null,
    ])],
  ];
  if ($sales) {
    $groups[] = ['Administración', ['documentos/factura*', 'cobros*', 'tarifas*', 'usuarios*', 'ajustes*', 'mi-cuenta*'], array_filter([
      ['/documentos/factura', 'Facturas', 'documentos/factura*', 'doc-factura'],
      ['/cobros', 'Cobros', 'cobros*', 'wallet', 'pendientes'],
      ['/tarifas', 'Tarifas', 'tarifas*', 'tag'],
      $admin ? ['/usuarios', 'Usuarios', 'usuarios*', 'user'] : null,
      $admin ? ['/ajustes', 'Ajustes', 'ajustes*', 'gear'] : null,
    ])];
  }
  // Área activa para la cinta (en Resumen: Comercial)
  $activeIdx = 0;
  foreach ($groups as $i => [$label, $pats, $items]) { if ($isOn($pats)) { $activeIdx = $i; break; } }
@endphp
    {{-- Escritorio: pestañas de área (la cinta con los botones va debajo de la cabecera) --}}
    <nav class="tabs-top" aria-label="Áreas">
      <a href="/" class="tab{{ request()->is('/') ? ' on' : '' }}" data-tab="home">{!! \App\Services\Icons::svg('home') !!}<span>Resumen</span></a>
      @foreach($groups as $i => [$label, $pats, $items])
        <button type="button" class="tab{{ $isOn($pats) ? ' on' : '' }}{{ $i === $activeIdx && ! request()->is('/') ? ' cur' : '' }}" data-tab="{{ $i }}">{{ $label }}</button>
      @endforeach
    </nav>
    {{-- Móvil: menús desplegables --}}
    <nav class="nav nav-m">
      <a href="/" class="{{ request()->is('/') ? 'on' : '' }}">Resumen</a>
      @foreach($groups as [$label, $pats, $items])
        <details class="menu{{ $isOn($pats) ? ' on' : '' }}">
          <summary>{{ $label }}<i></i></summary>
          <div class="menu-d">
            @foreach($items as $it)<a href="{{ $it[0] }}" class="{{ request()->is(...explode('|', $it[2])) ? 'on' : '' }}">{{ $it[1] }}@if(!empty($it[4])) {{ $it[4] }}@endif</a>@endforeach
          </div>
        </details>
      @endforeach
    </nav>
    @php $tc = \App\Models\Task::counters(); $unreadMsgs = \App\Models\Message::unreadForPanel(); @endphp
    <a class="bell{{ $unreadMsgs ? ' amber' : '' }}" href="/mensajes" title="{{ $unreadMsgs }} mensajes de clientes sin leer">💬@if($unreadMsgs)<b>{{ $unreadMsgs }}</b>@endif</a>
    @php $bellTasks = \App\Models\Task::with('customer')->pending()->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderByDesc('id')->limit(6)->get(); $bellUsers = \App\Models\User::where('active', true)->orderBy('name')->get(['id', 'name']); $hoy = now('Europe/Madrid')->toDateString(); @endphp
    <details class="menu bellm" id="bellm">
      <summary class="bell{{ $tc['overdue'] ? ' red' : ($tc['today'] ? ' amber' : '') }}" title="Avisos y tareas: {{ $tc['pending'] }} pendientes{{ $tc['overdue'] ? ', '.$tc['overdue'].' vencidos' : '' }}">🔔@if($tc['pending'])<b>{{ $tc['pending'] }}</b>@endif</summary>
      <div class="menu-d right bell-d">
        <div class="menu-h">Avisos y tareas<br><small>Los veis todos; si lo asignas, le sale a esa persona en «Mis pendientes».</small></div>
        <form method="post" action="/pendientes" class="bell-f">@csrf
          <input type="text" name="title" maxlength="300" placeholder="Nuevo aviso o tarea…" required>
          <div class="bell-r">
            <input type="date" name="due_date" value="{{ $hoy }}" title="Para cuándo">
            <select name="assigned_to" title="Para quién"><option value="">Para todos</option>@foreach($bellUsers as $bu)<option value="{{ $bu->id }}">{{ \Illuminate\Support\Str::before($bu->name.' ', ' ') }}</option>@endforeach</select>
            <button class="btn y sm" type="submit">Guardar</button>
          </div>
        </form>
        @forelse($bellTasks as $bt)
          @php $late = $bt->due_date && $bt->due_date->toDateString() < $hoy; $isToday = $bt->due_date && $bt->due_date->toDateString() === $hoy; @endphp
          <div class="bell-t{{ $late ? ' late' : ($isToday ? ' today' : '') }}">
            <form method="post" action="/pendientes/{{ $bt->id }}/hecho">@csrf<button type="submit" class="bell-ok" title="Marcar como hecho">✓</button></form>
            <a href="{{ $bt->customer ? '/clientes/'.$bt->customer->id : '/pendientes' }}"><span>{{ \Illuminate\Support\Str::limit($bt->title, 70) }}</span><small>@if($bt->due_date){{ $late ? 'Vencido · ' : ($isToday ? 'Hoy · ' : '') }}{{ $bt->due_date->format('d/m') }}@else Sin fecha @endif @if($bt->customer) · {{ \Illuminate\Support\Str::limit($bt->customer->displayName(), 26) }}@endif</small></a>
          </div>
        @empty
          <div class="small muted" style="padding:8px 12px">No hay nada pendiente.</div>
        @endforelse
        <a href="/pendientes" class="bell-all">Ver todos los avisos y tareas →</a>
      </div>
    </details>
    <form class="gs" method="get" action="/buscar" role="search"><input type="search" name="q" value="{{ request()->is('buscar') ? request('q') : '' }}" placeholder="Buscar cliente (nombre o nº), máquina, ref…" aria-label="Buscar"></form>
    <details class="menu me">
      <summary><span class="av">{{ mb_strtoupper(mb_substr($u->name, 0, 1)) }}</span><span class="nm">{{ \Illuminate\Support\Str::before($u->name, ' ') }}</span><i></i></summary>
      <div class="menu-d right">
        <div class="menu-h">{{ $u->name }}<br><small>{{ $u->roleLabel() }}</small></div>
        <a href="/mi-cuenta">Mi cuenta</a>
        <a href="/pendientes?ver=mias">Mis pendientes</a>
        <a href="/sugerencias">💡 Sugerencias a Claude</a>
        <form method="post" action="/salir">@csrf<button class="linkbtn" type="submit">Salir</button></form>
      </div>
    </details>
  </div>
  <div class="ribbon" id="ribbon">
    @foreach($groups as $i => [$label, $pats, $items])
      <div class="rb{{ $i === $activeIdx ? ' on' : '' }}" data-rb="{{ $i }}">
        @foreach($items as $it)
          <a href="{{ $it[0] }}" class="rb-i{{ request()->is(...explode('|', $it[2])) ? ' on' : '' }}">{!! \App\Services\Icons::svg($it[3] ?? 'piezas') !!}<span>{{ $it[1] }}@if(!empty($it[4]))<small>{{ $it[4] }}</small>@endif</span></a>
        @endforeach
      </div>
    @endforeach
  </div>
</header>
<script>
(function(){
  const tabs=document.querySelectorAll('.tabs-top .tab[data-tab]:not([data-tab=home])'), rbs=document.querySelectorAll('.ribbon .rb');
  tabs.forEach(t=>t.addEventListener('click',()=>{ tabs.forEach(x=>x.classList.toggle('cur',x===t)); rbs.forEach(r=>r.classList.toggle('on',r.dataset.rb===t.dataset.tab)); }));
})();
</script>
<main class="wrap">
  @php $fsErr = auth()->user()->canSeeSales() ? \Illuminate\Support\Facades\Cache::get('fs:err') : null; @endphp
  @if($fsErr)<div class="alert err" style="border-left:5px solid var(--bad)"><b>⚠ FactuSOL ha fallado a las {{ $fsErr['t'] }}</b> y puede que lo último no se haya guardado allí: {{ \Illuminate\Support\Str::limit($fsErr['m'], 160) }}. Mientras no se arregle, comprueba en FactuSOL lo que acabas de hacer. El aviso se quita solo cuando FactuSOL vuelva a responder.</div>@endif
  @if(session('ok'))<div class="alert ok">{{ session('ok') }}</div>@endif
  @if(session('error'))<div class="alert err">{{ session('error') }}</div>@endif
  @if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
  @yield('content')
</main>
@php
  $sgTitle = trim($__env->yieldContent('title', 'Panel'));
  $sgArea = null;
  foreach ($groups as [$gl, $gp, $gi]) { foreach ($gi as $it) { if (request()->is(...explode('|', $it[2]))) { $sgArea = $gl.' › '.$it[1]; break 2; } } }
  $sgSection = request()->is('/') ? 'Resumen' : ($sgArea ? ($sgArea === $sgTitle || str_ends_with($sgArea, $sgTitle) ? $sgArea : $sgArea.' › '.$sgTitle) : $sgTitle);
@endphp
<button type="button" class="sg-btn" id="sgBtn" title="Escribe una mejora o un fallo de esta sección: le llega a Claude">💡 <span>Sugerencia</span></button>
<dialog id="sgDlg" class="sg-dlg">
  <form id="sgForm">
    <div class="sg-h"><strong>💡 Sugerencia para Claude</strong><button type="button" class="sg-x" aria-label="Cerrar">×</button></div>
    <div class="small muted">Sección: <b id="sgSec">{{ \Illuminate\Support\Str::limit($sgSection, 90) }}</b></div>
    <textarea name="body" id="sgBody" rows="6" maxlength="5000" required placeholder="¿Qué cambiarías o qué falla aquí? Cuanto más concreto, mejor (qué botón, qué dato, qué esperabas)."></textarea>
    <input type="hidden" name="section" value="{{ \Illuminate\Support\Str::limit($sgSection, 118, '') }}">
    <input type="hidden" name="url" value="{{ \Illuminate\Support\Str::limit(request()->getRequestUri(), 490, '') }}">
    <div class="row" style="gap:8px;margin-top:10px;align-items:center">
      <button class="btn y" type="submit">Enviar</button>
      <a class="btn ghost sm" href="/sugerencias">Ver mis sugerencias</a>
      <span class="small muted" id="sgMsg"></span>
    </div>
  </form>
</dialog>
<style>
.sg-btn{position:fixed;right:16px;bottom:16px;z-index:900;border:0;border-radius:999px;padding:9px 14px;background:#1f1f1f;color:#fff;font-weight:700;font-size:13.5px;box-shadow:0 6px 18px rgba(0,0,0,.25);cursor:pointer}
.sg-btn:hover{background:#000}
@media (max-width:640px){.sg-btn span{display:none}.sg-btn{padding:10px 12px}}
@media print{.sg-btn{display:none}}
.sg-dlg{border:0;border-radius:14px;padding:16px 18px;width:min(94vw,560px);box-shadow:0 20px 50px rgba(0,0,0,.3)}
.sg-dlg::backdrop{background:rgba(0,0,0,.35)}
.sg-h{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;font-size:16px}
.sg-x{border:0;background:none;font-size:22px;cursor:pointer;line-height:1}
.sg-dlg textarea{width:100%;margin-top:10px;box-sizing:border-box;font:inherit;padding:10px;border:1px solid #cfcfcf;border-radius:10px}
</style>
<script>
(function(){
  var b=document.getElementById('sgBtn'),d=document.getElementById('sgDlg'),f=document.getElementById('sgForm'),m=document.getElementById('sgMsg');
  if(!b||!d||!d.showModal)return;
  b.addEventListener('click',function(){m.textContent='';d.showModal();document.getElementById('sgBody').focus();});
  d.querySelector('.sg-x').addEventListener('click',function(){d.close();});
  f.addEventListener('submit',function(e){
    e.preventDefault();var fd=new FormData(f),btn=f.querySelector('button[type=submit]');btn.disabled=true;m.textContent='Enviando…';
    fetch('/sugerencias',{method:'POST',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:fd})
      .then(function(r){if(!r.ok)throw 0;return r.json();})
      .then(function(j){m.textContent='✓ '+j.msg;f.reset();setTimeout(function(){d.close();},2500);})
      .catch(function(){m.textContent='No se ha podido enviar. Prueba otra vez.';})
      .finally(function(){btn.disabled=false;});
  });
})();
</script>
<script>
// Los menús desplegables se cierran al pulsar fuera o al abrir otro
document.addEventListener('click',function(e){document.querySelectorAll('details.menu[open]').forEach(function(d){if(!d.contains(e.target))d.removeAttribute('open');});});
document.querySelectorAll('details.menu>summary').forEach(function(s){s.addEventListener('click',function(){document.querySelectorAll('details.menu[open]').forEach(function(d){if(d!==s.parentElement)d.removeAttribute('open');});});});
</script>
@php $toastTasks = ($tc['overdue'] || $tc['today']) ? \App\Models\Task::with('customer')->pending()->whereDate('due_date', '<=', now('Europe/Madrid')->toDateString())->orderBy('due_date')->limit(5)->get() : collect(); @endphp
@if($toastTasks->isNotEmpty())
<div id="toast" class="toast{{ $tc['overdue'] ? ' red' : '' }}" data-key="{{ md5($toastTasks->pluck('id')->join(',').'|'.$toastTasks->pluck('updated_at')->join(',')) }}" hidden>
  <div class="toast-h"><strong>🔔 {{ $tc['overdue'] ? $tc['overdue'].' pendientes vencidos' : $tc['today'].' pendientes para hoy' }}</strong><button type="button" class="toast-x" aria-label="Cerrar">×</button></div>
  <ul>@foreach($toastTasks as $t)<li><a href="{{ $t->customer ? '/clientes/'.$t->customer->id : '/pendientes' }}">{{ \Illuminate\Support\Str::limit($t->title, 60) }}</a>@if($t->customer) <span class="muted small">· {{ \Illuminate\Support\Str::limit($t->customer->displayName(), 24) }}</span>@endif</li>@endforeach</ul>
  <a class="btn sm" href="/pendientes">Ver pendientes</a>
</div>
<script>
(function(){var t=document.getElementById('toast');if(!t)return;var k='toast:'+t.getAttribute('data-key');try{if(sessionStorage.getItem(k))return;}catch(e){}
t.hidden=false;t.querySelector('.toast-x').addEventListener('click',function(){t.hidden=true;try{sessionStorage.setItem(k,'1');}catch(e){}});})();
</script>
@endif
@else
  @yield('content')
@endauth

<script>
(function(){
  var tok=document.querySelector('meta[name=csrf-token]').content;
  function eur(n){return n.toLocaleString('es-ES',{minimumFractionDigits:2,maximumFractionDigits:2})+' €';}
  document.addEventListener('click',function(e){
    var b=e.target.closest('.ce-b');if(!b)return;
    e.preventDefault();e.stopPropagation();
    var box=b.closest('.ce'),art=box.dataset.art,price=parseFloat(box.dataset.price)||0,v=box.querySelector('.ce-v');
    if(box.querySelector('input'))return;
    var cur=v.textContent.replace(/[^\d,.-]/g,'').replace(/\./g,'');
    var i=document.createElement('input');i.type='text';i.inputMode='decimal';i.value=cur;i.style.cssText='width:90px;padding:2px 6px';
    var ok=document.createElement('button');ok.type='button';ok.className='btn sm';ok.textContent='Guardar en FactuSOL';
    var tar=parseInt(box.dataset.tariff||'0',10),pin=tar&&box.dataset.input?document.querySelector('input[name="'+box.dataset.input+'"]'):null;
    var c=document.createElement('label');c.style.cssText='margin-left:6px;font-size:12px';c.innerHTML=pin?'<input type="checkbox" checked> recalcular las tarifas y poner el PVP nuevo en esta línea':'<input type="checkbox"> recalcular PVP';
    var x=document.createElement('button');x.type='button';x.className='linkbtn small';x.textContent='cancelar';x.style.marginLeft='6px';
    var w=document.createElement('span');w.append(i,' ',ok,c,x);b.style.display='none';box.append(w);i.focus();i.select();
    var forced=false;function close(){w.remove();b.style.display='';}
    function save(){
      var fd=new FormData();fd.append('_token',tok);fd.append('coste',i.value);if(forced)fd.append('confirmar','1');if(c.querySelector('input').checked)fd.append('recalcular','1');
      ok.disabled=true;ok.textContent='Guardando…';
      fetch('/articulos/'+encodeURIComponent(art)+'/precios',{method:'POST',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'},body:fd})
        .then(function(r){return r.json().then(function(j){return [r.ok,j];});})
        .then(function(a){
          if(a[1].confirm&&!fd.has('confirmar')){ok.disabled=false;ok.textContent='Guardar en FactuSOL';if(confirm(a[1].confirm)){forced=true;save();}return;}
          if(!a[0]||!a[1].ok){alert(a[1].error||'FactuSOL no ha aceptado el cambio.');ok.disabled=false;ok.textContent='Guardar en FactuSOL';return;}
          var cost=a[1].cost;v.textContent=eur(cost);
          var np=pin&&c.querySelector('input').checked&&a[1].prices?parseFloat(a[1].prices[tar]):NaN;
          if(pin&&np>0){
            pin.value=np.toFixed(2);price=np;box.dataset.price=np;pin.style.background='#fff3d1';
            box.querySelector('.ce-m').textContent='· PVP tarifa '+tar+': '+eur(np)+' · guardando la línea…';
            close();var f=pin.form;if(f){if(f.requestSubmit){f.requestSubmit();}else{f.submit();}}
            return;
          }
          box.querySelector('.ce-m').textContent=(cost>0&&price>0)?'· margen '+(Math.round((price-cost)/price*1000)/10).toString().replace('.',',')+' % · guardado ✓':'· guardado ✓';
          close();
        }).catch(function(){alert('No se pudo guardar el coste.');ok.disabled=false;ok.textContent='Guardar en FactuSOL';});
    }
    ok.onclick=save;x.onclick=close;
    i.addEventListener('keydown',function(ev){if(ev.key==='Enter'){ev.preventDefault();save();}if(ev.key==='Escape')close();});
  });
  // Proveedor habitual del artículo: se elige de la lista de FactuSOL y se guarda allí
  var supList=null;
  document.addEventListener('click',function(e){
    var b=e.target.closest('.ce-p');if(!b)return;
    e.preventDefault();e.stopPropagation();
    var box=b.closest('[data-art]');if(!box||box.querySelector('select.ce-sel'))return;
    var art=box.dataset.art,pv=b.querySelector('.ce-pv');
    function open(list){
      var sel=document.createElement('select');sel.className='ce-sel';sel.style.cssText='max-width:230px;padding:2px 6px';
      var o=document.createElement('option');o.value='0';o.textContent='— sin proveedor —';sel.append(o);
      list.forEach(function(s){var op=document.createElement('option');op.value=s.codpro;op.textContent=s.name;if(String(s.codpro)===String(b.dataset.cod))op.selected=true;sel.append(op);});
      var ok=document.createElement('button');ok.type='button';ok.className='btn sm';ok.textContent='Guardar en FactuSOL';
      var x=document.createElement('button');x.type='button';x.className='linkbtn small';x.textContent='cancelar';x.style.marginLeft='6px';
      var w=document.createElement('span');w.append(sel,' ',ok,x);b.style.display='none';b.parentNode.insertBefore(w,b.nextSibling);sel.focus();
      function close(){w.remove();b.style.display='';}
      x.onclick=close;
      ok.onclick=function(){
        var fd=new FormData();fd.append('_token',tok);fd.append('codpro',sel.value);ok.disabled=true;ok.textContent='Guardando…';
        fetch('/articulos/'+encodeURIComponent(art)+'/proveedor',{method:'POST',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'},body:fd})
          .then(function(r){return r.json().then(function(j){return [r.ok,j];});})
          .then(function(a){
            if(!a[0]||!a[1].ok){alert(a[1].error||'FactuSOL no ha aceptado el cambio.');ok.disabled=false;ok.textContent='Guardar en FactuSOL';return;}
            b.dataset.cod=a[1].codpro;pv.textContent=a[1].name?(a[1].name.length>30?a[1].name.slice(0,29)+'…':a[1].name):'sin asignar';close();
          }).catch(function(){alert('No se pudo guardar el proveedor.');ok.disabled=false;ok.textContent='Guardar en FactuSOL';});
      };
    }
    if(supList){open(supList);return;}
    fetch('/articulos-proveedores',{headers:{'Accept':'application/json'}}).then(function(r){return r.json();}).then(function(l){supList=l;open(l);}).catch(function(){alert('No se pudo cargar la lista de proveedores.');});
  });
})();
</script>
<script>
// Evita envíos dobles (doble clic, Intro + Tab…): cada formulario se envía una sola vez.
document.addEventListener('submit',function(e){var f=e.target;if(e.defaultPrevented||!f||(f.method||'').toLowerCase()!=='post')return;
  if(f.dataset.busy){e.preventDefault();return;}f.dataset.busy='1';
  // Altas en FactuSOL (albaranes, facturas, entradas, pedidos): pueden tardar; el botón se queda bloqueado y avisa hasta que cambia la página
  var slow=/albaran|factura|entrada|pedido/i.test(f.getAttribute('action')||'');
  if(slow){var b=e.submitter||f.querySelector('button[type=submit],button:not([type])');if(b){setTimeout(function(){b.dataset.txt=b.innerHTML;b.innerHTML='⏳ Creando en FactuSOL…';b.disabled=true;b.style.opacity='.7';},0);}}
  setTimeout(function(){delete f.dataset.busy;},slow?180000:20000);});
window.addEventListener('pageshow',function(){document.querySelectorAll('form[data-busy]').forEach(function(f){delete f.dataset.busy;f.querySelectorAll('button[data-txt]').forEach(function(b){b.innerHTML=b.dataset.txt;b.disabled=false;b.style.opacity='';delete b.dataset.txt;});});});
</script>
<style>
  .psel{width:18px;height:18px;margin:0 8px 0 0;vertical-align:middle;cursor:pointer;accent-color:#FAB001;flex:0 0 auto}
  #pselbar{position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:900;background:#1F1F1F;color:#fff;border-radius:12px;padding:10px 14px;display:none;gap:10px;align-items:center;box-shadow:0 10px 30px rgba(0,0,0,.35);font-size:14px;max-width:94vw;flex-wrap:wrap;justify-content:center}
  #pselbar button{border:0;border-radius:8px;padding:8px 14px;font-weight:800;cursor:pointer;font-size:13.5px}
  #pselbar .go{background:#FAB001;color:#1F1F1F}#pselbar .al,#pselbar .no{background:#444;color:#fff}
  .doc>summary.psel-h{grid-template-columns:20px 40px 1fr auto 18px}
  .doc>summary.psel-h>.psel{margin:0;align-self:center}
  @media(max-width:860px){.doc>summary.psel-h{grid-template-columns:20px 36px 1fr}.doc>summary.psel-h .doc-r{grid-column:3}.doc>summary.psel-h>.psel{margin-top:9px;align-self:start}}
  @media print{#pselbar,.psel{display:none!important}.doc>summary.psel-h{grid-template-columns:40px 1fr auto}}
</style>
<div id="pselbar"><span id="pseln"></span><button type="button" class="go" id="pselgo">🖨 Imprimir juntos</button><button type="button" class="al" id="pselall">Marcar todos</button><button type="button" class="no" id="pselno">Quitar selección</button></div>
<script>
(function(){
  var items=[].slice.call(document.querySelectorAll('[data-print]'));if(!items.length)return;
  var bar=document.getElementById('pselbar'),n=document.getElementById('pseln');
  items.forEach(function(el){
    var c=document.createElement('input');c.type='checkbox';c.className='psel';c.title='Seleccionar para imprimir varios a la vez';c.setAttribute('aria-label','Seleccionar para imprimir');
    c.addEventListener('click',function(e){e.stopPropagation();});c.addEventListener('change',upd);
    var host=el.tagName==='TR'?el.querySelector('td'):(el.querySelector('summary')||el);
    if(host){host.insertBefore(c,host.firstChild);if(host.tagName==='SUMMARY')host.classList.add('psel-h');}
  });
  function sel(){return [].slice.call(document.querySelectorAll('.psel:checked'));}
  function upd(){var k=sel().length;bar.style.display=k?'flex':'none';n.textContent=k+' seleccionado'+(k===1?'':'s');}
  document.getElementById('pselgo').onclick=function(){var u=sel().map(function(c){return c.closest('[data-print]').getAttribute('data-print');});if(u.length)window.open('/imprimir-varios?docs='+encodeURIComponent(u.join(',')),'_blank');};
  document.getElementById('pselall').onclick=function(){[].forEach.call(document.querySelectorAll('.psel'),function(c){if(c.offsetParent!==null)c.checked=true;});upd();};
  document.getElementById('pselno').onclick=function(){[].forEach.call(document.querySelectorAll('.psel'),function(c){c.checked=false;});upd();};
})();
</script>
<script>
/* Al guardar o añadir una línea, la página vuelve a la misma altura en vez de saltar arriba, y el aviso sale abajo unos segundos */
(function(){
  var K='ps_scroll';
  try{
    var s=JSON.parse(sessionStorage.getItem(K)||'null');sessionStorage.removeItem(K);
    if(s&&s.p===location.pathname&&Date.now()-s.t<20000&&!location.hash){
      // El documento en el que se estaba trabajando (pedido, albarán…) se vuelve a abrir, para no tener que desplegarlo otra vez
      if(s.o){[].forEach.call(document.querySelectorAll('details[data-print]'),function(d){if(d.getAttribute('data-print')===s.o)d.open=true;});}
      var go=function(){window.scrollTo(0,s.y);};go();window.addEventListener('load',go);
      if(s.f){var el=document.getElementById(s.f);if(el){try{el.focus({preventScroll:true});}catch(e){el.focus();}}}
      var al=document.querySelector('.alert.err')||document.querySelector('.alert.ok');
      if(al&&s.y>160){
        var t=document.createElement('div');t.className='pstoast'+(al.classList.contains('err')?' err':'');t.textContent=al.textContent;
        t.style.cssText='position:fixed;left:50%;bottom:22px;transform:translateX(-50%);max-width:min(92vw,720px);z-index:9999;padding:12px 18px;border-radius:12px;font-weight:700;font-size:14.5px;line-height:1.35;box-shadow:0 10px 30px rgba(0,0,0,.28);cursor:pointer;background:'+(al.classList.contains('err')?'#a32020':'#1f1f1f')+';color:#fff';
        t.onclick=function(){t.remove();};document.body.appendChild(t);setTimeout(function(){t.remove();},al.classList.contains('err')?9000:4500);
      }
    }
  }catch(e){}
  document.addEventListener('submit',function(e){
    var f=e.target;if(!f||(f.getAttribute('method')||'').toLowerCase()!=='post')return;
    var od=f.closest('details[data-print]');
    try{sessionStorage.setItem(K,JSON.stringify({p:location.pathname,y:window.scrollY,t:Date.now(),f:(f.id==='addf'?'artIn':''),o:(od&&od.open?od.getAttribute('data-print'):'')}));}catch(x){}
  },true);
})();
</script>
</body>
</html>
