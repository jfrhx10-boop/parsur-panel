@extends('layout')
@section('title', 'Nuevo cliente')
@section('content')
<div class="head"><div><h1>Nuevo cliente</h1><div class="muted small">Se da de alta en FactuSOL. Todo se guarda en mayúsculas salvo el correo. Comprueba antes con el buscador que no exista ya.</div></div><a class="btn ghost sm" href="/clientes">← Clientes</a></div>
<div class="card" style="max-width:760px;margin-bottom:12px">
  <label for="pegar"><b>Pegar datos del cliente</b> <span class="muted small">(mensaje de WhatsApp o correo, tal cual)</span></label>
  <textarea id="pegar" rows="5" style="width:100%" placeholder="[11:13, 14/12/2026] +34 600 00 00 00: Nombre Apellidos&#10;Calle ..., nº ...&#10;14014 Córdoba&#10;DNI ..."></textarea>
  <div class="row" style="margin-top:6px;align-items:center"><button class="btn sm" type="button" id="pegarBtn">Rellenar el formulario</button><span class="muted small" id="pegarMsg">Revisa los campos antes de crear el cliente.</span></div>
</div>
<form class="card" method="post" action="/clientes/nuevo" style="max-width:760px">@csrf
  <div class="row"><div style="flex:2 1 320px"><label for="cn">Nombre fiscal *</label><input id="cn" name="name" value="{{ old('name') }}" required maxlength="100" style="text-transform:uppercase"></div>
    <div style="flex:1 1 160px"><label for="cnif">NIF / DNI</label><input id="cnif" name="nif" value="{{ old('nif') }}" maxlength="20" style="text-transform:uppercase"></div></div>
  <div class="row"><div style="flex:1 1 100%"><label for="cd">Dirección</label><input id="cd" name="address" value="{{ old('address') }}" maxlength="100" style="text-transform:uppercase"></div></div>
  <div class="row"><div style="flex:0 1 110px"><label for="cp">C. P.</label><input id="cp" name="postcode" value="{{ old('postcode') }}" maxlength="10"></div>
    <div style="flex:1 1 200px"><label for="cc">Población</label><input id="cc" name="city" value="{{ old('city') }}" maxlength="60" style="text-transform:uppercase"></div>
    <div style="flex:1 1 160px"><label for="cpr">Provincia</label><input id="cpr" name="province" value="{{ old('province') }}" maxlength="60" style="text-transform:uppercase"></div></div>
  <div class="row"><div style="flex:1 1 160px"><label for="ct">Teléfono</label><input id="ct" name="phone" value="{{ old('phone') }}" maxlength="30" inputmode="tel"></div>
    <div style="flex:2 1 260px"><label for="ce">Correo</label><input id="ce" type="email" name="email" value="{{ old('email') }}" maxlength="100"></div>
    <div style="flex:0 1 110px"><label for="ctar">Tarifa</label><select id="ctar" name="tariff">@for($i = 1; $i <= 6; $i++)<option value="{{ $i }}" @selected((int) old('tariff', 1) === $i)>{{ $i }}</option>@endfor</select></div></div>
  <div class="row" style="margin-top:10px"><button class="btn y" type="submit">Crear cliente en FactuSOL</button></div>
</form>
<script>
(function(){
var PROV={'01':'ÁLAVA','02':'ALBACETE','03':'ALICANTE','04':'ALMERÍA','05':'ÁVILA','06':'BADAJOZ','07':'ILLES BALEARS','08':'BARCELONA','09':'BURGOS','10':'CÁCERES','11':'CÁDIZ','12':'CASTELLÓN','13':'CIUDAD REAL','14':'CÓRDOBA','15':'A CORUÑA','16':'CUENCA','17':'GIRONA','18':'GRANADA','19':'GUADALAJARA','20':'GIPUZKOA','21':'HUELVA','22':'HUESCA','23':'JAÉN','24':'LEÓN','25':'LLEIDA','26':'LA RIOJA','27':'LUGO','28':'MADRID','29':'MÁLAGA','30':'MURCIA','31':'NAVARRA','32':'OURENSE','33':'ASTURIAS','34':'PALENCIA','35':'LAS PALMAS','36':'PONTEVEDRA','37':'SALAMANCA','38':'SANTA CRUZ DE TENERIFE','39':'CANTABRIA','40':'SEGOVIA','41':'SEVILLA','42':'SORIA','43':'TARRAGONA','44':'TERUEL','45':'TOLEDO','46':'VALENCIA','47':'VALLADOLID','48':'BIZKAIA','49':'ZAMORA','50':'ZARAGOZA','51':'CEUTA','52':'MELILLA'};
var CALLE=/\b(c\/|calle|cl\.?|avda\.?|avenida|av\.|plaza|pza\.?|paseo|camino|carretera|ctra\.?|barrio|bº|urb\.?|urbanizaci[oó]n|pol[ií]gono|pol\.|p\.?\s?i\.?|parcela|partida|traves[ií]a|ronda|nave|apartado|lugar|finca|cortijo|diseminado|n[ºo°]\s*\d|\d+\s*(º|ª|bajo|izq|dcha))/i;
function $(i){return document.getElementById(i);}
function set(i,v){if(v&&$(i)&&!$(i).value){$(i).value=v;}}
$('pegarBtn').addEventListener('click',async function(){
  var t=$('pegar').value;if(!t.trim())return;var b=this;b.disabled=true;$('pegarMsg').textContent='Leyendo…';
  try{var fd=new FormData();fd.append('_token',document.querySelector('meta[name=csrf-token]').content);fd.append('texto',t);
    var r=await fetch('/clientes/leer-datos',{method:'POST',body:fd,headers:{Accept:'application/json'}}).then(function(x){return x.json();});
    if(r&&r.ok){var d=r.data,map={cn:'name',cnif:'nif',cd:'address',cp:'postcode',cc:'city',cpr:'province',ct:'phone',ce:'email'},n=0;
      Object.keys(map).forEach(function(k){var v=(d[map[k]]||'').trim();if(v){$(k).value=(k==='ce'?v.toLowerCase():(k==='ct'||k==='cp'?v:v.toUpperCase()));n++;}});
      $('pegarMsg').textContent='Rellenados '+n+' campos.'+(d.shipping?' Dirección de envío distinta: '+d.shipping.toUpperCase()+' (ponla en el pedido).':'')+' Revisa antes de crear el cliente.';b.disabled=false;return;}
  }catch(e){}
  b.disabled=false;local(t);
});
function local(t){
  var lines=t.split(/\r?\n/).map(function(l){return l.replace(/^\s*\[[^\]]*\]\s*[^:]{0,40}:\s*/,'').trim();}).filter(Boolean);
  var all=lines.join('\n'),hecho=[];
  var em=all.match(/[\w.+-]+@[\w-]+\.[\w.-]+/);if(em){set('ce',em[0].toLowerCase());hecho.push('correo');}
  var id=all.match(/\b([0-9]{8}\s?-?\s?[A-Za-z]|[XYZxyz]\s?-?[0-9]{7}\s?-?[A-Za-z]|[ABCDEFGHJNPQRSUVWabcdefghjnpqrsuvw]\s?-?[0-9]{7}[0-9A-Ja-j])\b/);
  if(id){set('cnif',id[1].replace(/[\s-]/g,'').toUpperCase());hecho.push('NIF');}
  var tel=all.replace(/\b\d{5}\b(?!\s?\d)/g,' ').match(/(?:\+?34[\s.]?)?[6789]\d{2}[\s.]?\d{2,3}[\s.]?\d{2,3}[\s.]?\d{0,3}/);
  var head=t.match(/\]\s*(\+?\d[\d\s]{8,16}\d)\s*:/);var telv=(head?head[1]:(tel?tel[0]:'')).replace(/\D/g,'').replace(/^34(?=\d{9}$)/,'');
  if(telv.length===9){set('ct',telv);hecho.push('teléfono');}
  var addr='',cityLine='',name='';
  lines.forEach(function(l){
    var clean=l.replace(/^(nombre|direcci[oó]n( de env[ií]o)?|domicilio|dni|nif|cif|tel[eé]fono|tlf|m[oó]vil|correo|email|poblaci[oó]n|localidad|provincia|c\.?\s?p\.?)\s*:?\s*/i,'');
    if(/@/.test(clean)||(id&&clean.replace(/[\s-]/g,'').toUpperCase().indexOf(id[1].replace(/[\s-]/g,'').toUpperCase())>=0&&clean.length<25))return;
    var cp=clean.match(/\b(\d{5})\b/);
    if(cp&&!$('cp').value){var pr=PROV[cp[1].slice(0,2)];if(pr){set('cp',cp[1]);set('cpr',pr);hecho.push('C.P. y provincia');var rest=clean.replace(cp[0],' ').replace(/,/g,' ').replace(/\s+/g,' ').trim();
      if(CALLE.test(rest)){var m=rest.match(/^(.*\d[^ ]*)\s+([A-Za-zÁÉÍÓÚÑÜáéíóúñü' .()-]+)$/);if(m){addr=addr||m[1];cityLine=cityLine||m[2];}else addr=addr||rest;}else cityLine=cityLine||rest;return;}}
    if(CALLE.test(clean)){addr=addr||clean;return;}
    if(!/\d/.test(clean)&&clean.split(/\s+/).length>=2&&clean.split(/\s+/).length<=7&&!name)name=clean;
    else if(!/\d/.test(clean)&&!cityLine&&addr)cityLine=clean;
  });
  if(name){set('cn',name.toUpperCase());hecho.push('nombre');}
  if(addr){set('cd',addr.replace(/,\s*$/,'').toUpperCase());hecho.push('dirección');}
  if(cityLine){var c=cityLine.replace(/\b(espa[nñ]a)\b/i,'').replace(/,/g,' ').trim();var prv=$('cpr').value;if(prv)c=c.replace(new RegExp('\\b'+prv.normalize('NFD').replace(/[\u0300-\u036f]/g,'')+'\\b','i'),'').trim();set('cc',c.toUpperCase());hecho.push('población');}
  $('pegarMsg').textContent=hecho.length?('Rellenado: '+hecho.join(', ')+'. Revisa los campos antes de crear el cliente.'):'No he reconocido datos: rellénalos a mano.';
}
})();
</script>
@endsection
