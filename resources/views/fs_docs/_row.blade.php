@php
  // $d: FsDoc · $party: Customer|FsSupplier|null · $partyUrl: string|null · $open: bool · $hideParty: bool
  $open = $open ?? false; $hideParty = $hideParty ?? false;
@endphp
<details class="doc t-{{ $d->type }} st-{{ $d->statusClass() }}"{{ $open ? ' open' : '' }} data-print="/documentos/{{ $d->type }}/{{ $d->year }}/{{ $d->code }}/pdf">
  <summary>
    @if($d->type === 'entrada' && (int) $d->status === 0 && ($facSel ?? false))<input type="checkbox" class="fac-sel" value="{{ $d->year }}-{{ $d->code }}" data-pro="{{ $d->codpro }}" data-tot="{{ $d->total }}" data-n="{{ $d->code }}" data-su="{{ $d->ext_ref }}" title="Marcar para pasar a factura recibida" onclick="event.stopPropagation()" onchange="facSelChanged()" style="width:18px;height:18px;margin:0 8px 0 0;flex:none">@elseif($d->type === 'entrada' && ($facSel ?? false))<span class="fac-sel" aria-hidden="true"></span>@endif
    <span class="doc-ic">{!! \App\Services\Icons::svg('doc-'.$d->type) !!}</span>
    <span class="doc-main">
      <span class="doc-n" style="white-space:nowrap">{{ $d->typeLabel() }} <b>{{ $d->number() }}</b> <span class="doc-d">{{ $d->date?->format('d/m/Y') }}</span>@if(in_array($d->type, ['entrada', 'facturarec'], true) && $d->ext_ref) <span class="doc-d">· <span class="dn-su">{{ $d->type === 'facturarec' ? 'su factura' : 'su albarán' }}</span> <b style="color:var(--ink)">{{ $d->ext_ref }}</b></span>@endif</span>
      @if(!$hideParty)<span class="doc-p">@if($party)<span class="doc-pn" title="{{ $party->displayName() }}">{{ $party->displayName() }}</span> <a class="doc-pl" href="{{ $partyUrl }}" onclick="event.stopPropagation()" title="Abrir la ficha">ficha ↗</a>@if($d->codcli && !str_contains($partyUrl ?? '', 'proveedores')) <span class="small muted">#{{ $d->codcli }}</span>@endif @else<span class="doc-pn" title="{{ $d->customer_name }}">{{ $d->customer_name }}</span>@if($d->phoneInName()) <a class="wa-mini" onclick="event.stopPropagation()" target="_blank" rel="noopener" href="https://wa.me/{{ str_starts_with($d->phoneInName(), '34') ? $d->phoneInName() : '34'.$d->phoneInName() }}" title="WhatsApp">WhatsApp</a>@endif @endif</span>@endif
      @php $fop = $d->fopName() ?: (($d->type === 'factura' && $party instanceof \App\Models\Customer) ? $party->paymentTerms() : null); @endphp
      {{-- Tres huecos fijos (líneas, máquina, forma de pago), aunque estén vacíos, para que las columnas queden alineadas en la vista compacta --}}
      <span class="doc-m"><span class="dm-l">{{ $d->lines_count }} {{ $d->lines_count === 1 ? 'línea' : 'líneas' }}</span><span class="dm-r">@if($d->ref)<span class="doc-chip" title="Máquina / referencia: {{ $d->ref }}">{{ $d->ref }}</span>@endif @if($d->ext_ref && ! in_array($d->type, ['entrada', 'facturarec'], true))<span title="Su albarán {{ $d->ext_ref }}">su albarán {{ $d->ext_ref }}</span>@endif</span><span class="dm-f">@if($fop)<span class="doc-fop" title="Forma de pago en FactuSOL: {{ $fop }}">{{ $fop }}</span>@endif</span></span>
    </span>
    <span class="doc-r">
      <span class="doc-t">{{ eur($d->total) }}</span>
      <span class="badge {{ $d->statusClass() }}">{{ $d->statusLabel() }}</span>
      @if($d->type === 'albaran' && (int) $d->paid > 0)<span class="badge ok cob">Cobrado</span>@endif
      @if($d->type === 'factura')<span class="small muted fs-cobro"@if((int) $d->status > 0) data-cobro="{{ $d->year }}-{{ $d->code }}"@endif></span>@endif
    </span>
  </summary>
  @include('customers._doclines', ['d' => $d])
  <div class="doc-actions"><a class="btn ghost sm" href="/documentos/{{ $d->type }}/{{ $d->year }}/{{ $d->code }}/pdf" target="_blank" rel="noopener">📄 PDF / Imprimir</a>
    @if(in_array($d->type, ['entrada', 'facturarec'], true) && auth()->user()?->canSeeSales())
      <form method="post" action="/documentos/{{ $d->type }}/{{ $d->year }}/{{ $d->code }}/su-numero" class="row" style="display:inline-flex;gap:6px;align-items:center">@csrf
        <label class="small" for="sn{{ $d->id }}" style="margin:0">{{ $d->type === 'facturarec' ? 'Nº de su factura' : 'Nº de su albarán' }}</label>
        <input id="sn{{ $d->id }}" name="numero" value="{{ $d->ext_ref }}" maxlength="20" style="width:150px;padding:6px 8px">
        <button class="btn ghost sm" type="submit">Guardar</button>
      </form>
    @endif
    @if($d->type === 'albaran' && (int) $d->status === 0 && auth()->user()?->canSeeSales())
      <form method="post" action="/albaranes/{{ $d->year }}/{{ $d->code }}/cobro" style="display:inline" onsubmit="return confirm('{{ (int) $d->paid > 0 ? '¿Quitar la marca de cobrado de este albarán en FactuSOL?' : '¿Marcar este albarán como cobrado en FactuSOL?' }}')">@csrf
        <input type="hidden" name="cobrado" value="{{ (int) $d->paid > 0 ? 0 : 1 }}">
        <button class="btn sm {{ (int) $d->paid > 0 ? 'ghost' : '' }}" type="submit">{{ (int) $d->paid > 0 ? 'Quitar cobrado' : 'Marcar cobrado' }}</button>
      </form>
    @endif
  </div>
</details>
