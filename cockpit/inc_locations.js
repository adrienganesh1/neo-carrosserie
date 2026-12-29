/* Locations & contraventions — interface du cockpit. Les données sont sur le serveur (inc_locations.php). */
(function(){
['loc-modal','loc-toast','loc-print'].forEach(id=>{const d=document.createElement('div');d.id=id;d.className=id==='loc-print'?'':id;if(id==='loc-modal')d.hidden=true;document.body.appendChild(d)});
})();
const LOGO='/cockpit/logo-neo-clair.svg?v=1';
const API='/cockpit/?p=locations&api=';
const COLLS=['vehicules','clients','locations','contraventions'];
function empty(){return{vehicules:[],clients:[],locations:[],contraventions:[],params:{societe:'Neo Carrosserie Sàrl',adresse:'Chemin de St-Triphon 22',npa:'1860',ville:'Aigle',tel:'+41 21 533 56 56',email:'',iban:'',signataire:'',fraisAdmin:30,marge:0,delaiFacture:30,tauxTVA:8.1,baseTVA:'frais',numTVA:''}}}
let S=empty();
/* ============ Échanges avec le serveur ============ */
async function appel(api,body){
 const opt={credentials:'same-origin',headers:{}};
 if(body!==undefined){opt.method='POST';opt.headers['X-CSRF']=LOC_CFG.csrf;
  if(body instanceof FormData)opt.body=body;else{opt.headers['Content-Type']='application/json';opt.body=JSON.stringify(body)}}
 let r;try{r=await fetch(API+api,opt)}catch(e){throw new Error('serveur injoignable (vérifiez la connexion internet)')}
 if(!(r.headers.get('content-type')||'').includes('application/json'))throw new Error('session terminée : rechargez la page et reconnectez-vous');
 const d=await r.json();
 if(!r.ok){const e=new Error(d.error||'erreur '+r.status);e.code=r.status;throw e}
 return d}

/* copie de la dernière version reçue : seules les fiches réellement modifiées sont envoyées */
let SNAP={rows:{},params:{}};
const sig=(coll,o)=>JSON.stringify(Object.keys(o).filter(k=>k!=='rev'&&!(coll==='clients'&&k==='scans')).sort().map(k=>[k,String(o[k]??'')]));
function photo(){SNAP={rows:{},params:{}};
 for(const c of COLLS){SNAP.rows[c]={};for(const o of S[c])SNAP.rows[c][o.id]={s:sig(c,o),rev:o.rev}}
 for(const k in S.params)SNAP.params[k]=String(S.params[k]??'')}
async function charger(){const d=await appel('data'),e=empty();S={...e,...d.data,params:{...e.params,...d.params}};photo()}
let envois=Promise.resolve();
function save(){
 const ops=[],dels=[],params={};
 for(const c of COLLS){const seen=new Set();
  for(const o of S[c]){seen.add(o.id);const a=SNAP.rows[c][o.id],s=sig(c,o);
   if(!a||a.s!==s){const rev=a?a.rev:null;ops.push({t:'upsert',c,o:{...o},v:rev});o.rev=(rev||0)+1;SNAP.rows[c][o.id]={s,rev:o.rev}}}
  for(const id in SNAP.rows[c])if(!seen.has(id)){dels.unshift({t:'delete',c,id,v:SNAP.rows[c][id].rev});delete SNAP.rows[c][id]}}
 for(const k in S.params){const v=String(S.params[k]??'');if(SNAP.params[k]!==v){params[k]=v;SNAP.params[k]=v}}
 if(!ops.length&&!dels.length&&!Object.keys(params).length)return envois;
 envois=envois.then(()=>appel('save',{ops:ops.concat(dels),params})).catch(async e=>{
  closeModal();
  alert(e.code===409?'Cette fiche vient d’être modifiée par un autre utilisateur. Les données sont rechargées : refaites votre modification.':'Non enregistré : '+e.message);
  try{await charger();render()}catch(x){}
 });
 return envois}
const enregistre=()=>envois;

/* Scans des permis */
const scanUrl=id=>API+'scan&id='+encodeURIComponent(id);
const SCANS={};
const DB={
 async put(o){await appel('scan_add',o)},
 async del(id){await appel('scan_del',{id})},
 async ofClient(cid){const d=await appel('scans&client='+encodeURIComponent(cid));return d.scans.map(s=>(SCANS[s.id]={...s,data:scanUrl(s.id)}))},
 async get(id){return SCANS[id]}
};
async function importer(f){if(!f)return;if(!confirm('Ajouter au cockpit les données de « '+f.name+' » ? Les fiches déjà présentes ne sont pas écrasées.'))return;
 const fd=new FormData();fd.append('base',f);
 try{const r=await appel('import',fd),n=r.ajoute;await charger();render();
  alert(`Repris : ${n.vehicules} véhicules, ${n.clients} clients, ${n.locations} locations, ${n.contraventions} contraventions, ${n.scans} scans. Ignorés (déjà présents ou invalides) : ${n.ignores}.`)}
 catch(e){alert('Reprise impossible : '+e.message)}}

/* ============ Utilitaires ============ */
const $=s=>document.querySelector(s);
const uid=()=>Date.now().toString(36)+Math.random().toString(36).slice(2,7);
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const normPlate=p=>String(p||'').toUpperCase().replace(/[^A-Z0-9]/g,'');
const ts=v=>v?new Date(v).getTime():NaN;
const fmtDT=v=>v?new Date(v).toLocaleString('fr-CH',{dateStyle:'short',timeStyle:'short'}):'—';
const fmtD=v=>v?new Date(String(v).length===10?v+'T00:00':v).toLocaleDateString('fr-CH'):'—';
const chf=n=>'CHF '+(Number(n)||0).toLocaleString('fr-CH',{minimumFractionDigits:2,maximumFractionDigits:2});
const today=()=>new Date().toLocaleDateString('sv-SE');
const byId=(c,id)=>S[c].find(x=>x.id===id);
const cName=c=>c?`${c.prenom||''} ${c.nom||''}`.trim()||'(sans nom)':'—';
const vLabel=v=>v?`${v.plaque}${v.marque||v.modele?' · '+[v.marque,v.modele].filter(Boolean).join(' '):''}`:'—';
const daysTo=d=>d?Math.ceil((ts(d+'T23:59')-Date.now())/864e5):null;
function toast(m){const t=$('#loc-toast');t.textContent=m;t.classList.add('show');clearTimeout(t._t);t._t=setTimeout(()=>t.classList.remove('show'),1800)}
function modal(html,wide){const m=$('#loc-modal');m.innerHTML=`<div class="dlg ${wide?'wide':''}">${html}</div>`;m.hidden=false;m.scrollTop=0}
function closeModal(){stopCam();$('#loc-modal').hidden=true;$('#loc-modal').innerHTML=''}
$('#loc-modal').addEventListener('mousedown',e=>{if(e.target.id==='loc-modal')closeModal()});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!$('#loc-modal').hidden)closeModal()});

/* ============ Logique métier ============ */
function locStatut(l){const n=Date.now();if(n<ts(l.debut))return'reservee';if(l.fin&&n>ts(l.fin))return'terminee';return'en_cours'}
const LSTAT={reservee:['Réservée','info'],en_cours:['En cours','warn'],terminee:['Terminée','muted']};
const CSTAT={a_traiter:['À traiter','bad'],designe:['Conducteur désigné','info'],refacture:['Refacturée au client','warn'],paye:['Payée / remboursée','ok'],classe:['Classée','muted']};
const pill=([t,c])=>`<span class="pill ${c}">${t}</span>`;

/* Rapprochement : trouve la location active au moment de l'infraction */
function rapprocher(c){
 if(c.locationId){const l=byId('locations',c.locationId);if(l)return{type:'manuel',loc:l};}
 const p=normPlate(c.plaque),t=ts(c.dateHeure),m=(Number(S.params.marge)||0)*6e4;
 const vids=S.vehicules.filter(v=>normPlate(v.plaque)===p).map(v=>v.id);
 if(!vids.length)return{type:'inconnu',cands:[]};
 const cands=S.locations.filter(l=>vids.includes(l.vehiculeId)&&ts(l.debut)-m<=t&&t<=(l.fin?ts(l.fin):Infinity)+m);
 if(cands.length===1)return{type:'auto',loc:cands[0],cands};
 if(cands.length>1)return{type:'conflit',cands};
 return{type:'hors',cands:[],vids};
}
const RTYPE={auto:['Rapprochée','ok'],manuel:['Attribuée manuellement','ok'],conflit:['Conflit','bad'],hors:['Hors location','warn'],inconnu:['Véhicule inconnu','bad']};
function rapLabel(r){if(r.loc){const cl=byId('clients',r.loc.clientId);return`<b>${esc(cName(cl))}</b><br><span class="small muted">${RTYPE[r.type][0]}</span>`}return pill(RTYPE[r.type])}

/* ============ Formulaires ============ */
const SCHEMAS={
 vehicules:{nouveau:'Nouveau véhicule',edit:'Modifier le véhicule',fields:[['plaque','Plaque','text',1],['marque','Marque'],['modele','Modèle'],['couleur','Couleur'],['annee','Année','number'],['vin','N° châssis (VIN)']]},
 clients:{nouveau:'Nouveau client',edit:'Modifier le client',fields:[['prenom','Prénom'],['nom','Nom','text',1],['naissance','Date de naissance','date'],['nationalite','Nationalité'],['adresse','Adresse','text',0,'full'],['npa','NPA'],['ville','Localité'],['pays','Pays'],['tel','Téléphone','tel'],['email','E-mail','email'],['permis','N° permis de conduire'],['permisPays','Permis délivré par (pays/canton)'],['permisExpire','Permis valable jusqu’au','date'],['notes','Notes','textarea',0,'full']]},
 locations:{nouveau:'Nouvelle location',edit:'Modifier la location',fields:[['vehiculeId','Véhicule','vehicule',1],['clientId','Client (conducteur)','client',1],['debut','Début (prise du véhicule)','datetime-local',1],['fin','Fin (retour du véhicule)','datetime-local',1],['contrat','N° contrat'],['prix','Prix total (CHF)','number'],['kmDepart','Km départ','number'],['kmRetour','Km retour','number'],['caution','Caution (CHF)','number'],['notes','Notes','textarea',0,'full']]},
 contraventions:{nouveau:'Nouvelle contravention',edit:'Modifier la contravention',fields:[['plaque','Plaque du véhicule','plaque',1],['dateHeure','Date & heure de l’infraction','datetime-local',1],['lieu','Lieu'],['motif','Motif / infraction'],['montant','Montant de l’amende (CHF)','number'],['autorite','Autorité émettrice (nom & adresse)','textarea'],['reference','N° de référence / bulletin'],['recu','Reçue le','date'],['echeance','Délai (paiement / désignation)','date'],['statut','Statut','statut'],['notes','Notes','textarea',0,'full']]}
};
function field(f,val){const[k,label,type='text',req,cls]=f,r=req?'required':'';let h;
 if(type==='textarea')h=`<textarea name="${k}">${esc(val)}</textarea>`;
 else if(type==='vehicule')h=`<select name="${k}" ${r}><option value="">— choisir —</option>${S.vehicules.map(v=>`<option value="${v.id}" ${v.id===val?'selected':''}>${esc(vLabel(v))}</option>`).join('')}</select>`;
 else if(type==='client')h=`<select name="${k}" ${r}><option value="">— choisir —</option>${[...S.clients].sort((a,b)=>cName(a).localeCompare(cName(b))).map(c=>`<option value="${c.id}" ${c.id===val?'selected':''}>${esc(cName(c))}</option>`).join('')}</select>`;
 else if(type==='statut')h=`<select name="${k}">${Object.entries(CSTAT).map(([s,[t]])=>`<option value="${s}" ${s===val?'selected':''}>${t}</option>`).join('')}</select>`;
 else if(type==='plaque')h=`<input name="${k}" list="dl-plaques" value="${esc(val)}" ${r} autocomplete="off"><datalist id="dl-plaques">${S.vehicules.map(v=>`<option value="${esc(v.plaque)}">`).join('')}</datalist>`;
 else h=`<input type="${type}" name="${k}" value="${esc(val)}" ${r} ${type==='number'?'step="any"':''}>`;
 return`<label class="${cls||''}">${esc(label)}${req?' *':''}${h}</label>`;
}
function openForm(coll,id,preset={},opt={}){
 const sc=SCHEMAS[coll];
 const obj=id?byId(coll,id):{...(coll==='contraventions'?{statut:'a_traiter',recu:today()}:{}),...preset};
 const vals={...obj};for(const k in preset)if(!vals[k])vals[k]=preset[k];
 if(coll==='locations'&&!id&&(!S.vehicules.length||!S.clients.length)){alert('Ajoutez d’abord au moins un véhicule et un client.');return}
 modal(`<h2>${opt.title||(id?sc.edit:sc.nouveau)}</h2>${opt.header||''}<form id="f" class="grid">${sc.fields.map(f=>field(f,vals[f[0]])).join('')}
  <div class="full" id="fwarn"></div>
  <div class="actions full"><button type="button" onclick="closeModal()">Annuler</button><button class="primary">Enregistrer</button></div></form>`);
 const form=$('#f');
 const check=()=>{if(coll==='locations')$('#fwarn').innerHTML=locWarnings(Object.fromEntries(new FormData(form)),id);
  if(coll==='contraventions'){const d=Object.fromEntries(new FormData(form));$('#fwarn').innerHTML=d.plaque&&d.dateHeure?apercuRap(d):''}};
 form.addEventListener('input',check);form.addEventListener('change',check);check();
 form.onsubmit=e=>{e.preventDefault();const d=Object.fromEntries(new FormData(form));
  sc.fields.forEach(([k,,t])=>{if(t==='number')d[k]=d[k]===''?'':Number(d[k])});
  if(coll==='locations'&&d.fin&&d.fin<=d.debut){alert('La fin doit être après le début.');return}
  if(coll==='vehicules'&&S.vehicules.some(v=>v.id!==id&&normPlate(v.plaque)===normPlate(d.plaque))){alert('Cette plaque existe déjà.');return}
  let nid=id;
  if(id)Object.assign(obj,d);else{nid=uid();S[coll].push({id:nid,...d,cree:new Date().toISOString()})}
  save();closeModal();render();toast('Enregistré');
  if(opt.onSaved){opt.onSaved(nid);return}
  if(coll==='clients'&&!id)openClient(nid);
  if(coll==='contraventions'&&!id)openContr(nid);
 };
}
function locWarnings(d,id){const w=[];
 if(d.vehiculeId&&d.debut&&d.fin){const ov=S.locations.filter(l=>l.id!==id&&l.vehiculeId===d.vehiculeId&&ts(l.debut)<ts(d.fin)&&ts(d.debut)<ts(l.fin||'9999-12-31'));
  ov.forEach(l=>w.push(`⚠ Chevauche la location de <b>${esc(cName(byId('clients',l.clientId)))}</b> (${fmtDT(l.debut)} → ${fmtDT(l.fin)})`))}
 if(d.clientId){const c=byId('clients',d.clientId);
  if(c&&!c.permis)w.push('⚠ N° de permis non renseigné pour ce client');
  if(c&&!(c.scans||0))w.push('⚠ Aucun scan du permis pour ce client');
  if(c&&c.permisExpire&&d.fin&&c.permisExpire<d.fin.slice(0,10))w.push(`⚠ Permis expiré / expire le ${fmtD(c.permisExpire)}`)}
 return w.length?`<div class="box warn small">${w.join('<br>')}</div>`:''}
function apercuRap(d){const r=rapprocher(d);
 if(r.loc){const c=byId('clients',r.loc.clientId);return`<div class="box ok small">✔ Conducteur trouvé : <b>${esc(cName(c))}</b> — location du ${fmtDT(r.loc.debut)} au ${fmtDT(r.loc.fin)}</div>`}
 const msg={conflit:'Plusieurs locations correspondent — à choisir après enregistrement.',hors:'Aucune location active à ce moment (véhicule au garage ?).',inconnu:'Plaque inconnue dans vos véhicules.'}[r.type];
 return`<div class="box ${r.type==='hors'?'warn':'bad'} small">${msg}</div>`}

function del(coll,id){
 if(coll==='vehicules'&&S.locations.some(l=>l.vehiculeId===id)){alert('Ce véhicule a des locations : supprimez-les d’abord.');return}
 if(coll==='clients'&&S.locations.some(l=>l.clientId===id)){alert('Ce client a des locations : supprimez-les d’abord.');return}
 if(!confirm('Supprimer définitivement cet élément ?'))return;
 if(coll==='locations')S.contraventions.forEach(c=>{if(c.locationId===id)c.locationId=''});
 S[coll]=S[coll].filter(x=>x.id!==id);save();closeModal();render();toast('Supprimé');
}
/* ============ Scans permis ============ */
function compress(file){return new Promise((res,rej)=>{
 if(!file.type.startsWith('image/')){const fr=new FileReader();fr.onload=()=>res(fr.result);fr.onerror=rej;fr.readAsDataURL(file);return}
 const img=new Image(),u=URL.createObjectURL(file);
 img.onload=()=>{const k=Math.min(1,2000/Math.max(img.width,img.height)),c=document.createElement('canvas');c.width=Math.round(img.width*k);c.height=Math.round(img.height*k);
  const g=c.getContext('2d');g.fillStyle='#fff';g.fillRect(0,0,c.width,c.height);g.drawImage(img,0,0,c.width,c.height);URL.revokeObjectURL(u);res(c.toDataURL('image/jpeg',.85))};
 img.onerror=()=>rej(new Error('Image illisible'));img.src=u})}
async function addScans(cid,files,label){
 const lab=label||$('#scanlab')?.value||'Permis';
 for(const f of files){if(!/^image\/|application\/pdf/.test(f.type)){alert(f.name+' : seuls les images et PDF sont acceptés');continue}
  try{const data=await compress(f);if(data.length>8e6)throw new Error(f.name+' : fichier trop lourd (6 Mo au maximum)');await DB.put({id:uid(),clientId:cid,label:lab,type:f.type.startsWith('image/')?'image/jpeg':f.type,nom:f.name,data,date:new Date().toISOString()})}
  catch(e){alert('Erreur : '+e.message)}}
 await syncScanCount(cid);openClient(cid);toast('Scan ajouté')}
/* --- Caméra (webcam ou téléphone) --- */
let _stream=null;
function stopCam(){if(_stream){_stream.getTracks().forEach(t=>t.stop());_stream=null}}
async function camera(title,onShot){
 if(!navigator.mediaDevices?.getUserMedia){alert('Caméra non disponible dans ce navigateur. Utilisez « Choisir un fichier ».');return}
 try{_stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:'environment',width:{ideal:1920},height:{ideal:1080}}})}
 catch(e){alert('Impossible d’accéder à la caméra ('+e.message+'). Vérifiez qu’une caméra est branchée et autorisez l’accès.');return}
 modal(`<h2>${esc(title)}</h2><p class="small muted" style="margin-top:-8px">Posez le permis bien à plat, sans reflet, et cadrez-le dans le rectangle.</p>
 <div style="position:relative"><video id="vid" autoplay playsinline muted style="width:100%;border-radius:8px;background:#000;display:block"></video>
 <div style="position:absolute;inset:14% 12%;border:3px dashed #ffffffb0;border-radius:14px;pointer-events:none"></div></div>
 <div class="actions"><button id="camno">Annuler</button><button class="primary" id="camshot">📸 Capturer</button></div>`,true);
 const v=$('#vid');v.srcObject=_stream;
 $('#camno').onclick=()=>{stopCam();onShot(null)};
 $('#camshot').onclick=()=>{if(!v.videoWidth)return;const c=document.createElement('canvas');c.width=v.videoWidth;c.height=v.videoHeight;c.getContext('2d').drawImage(v,0,0);stopCam();
  c.toBlob(b=>onShot(new File([b],'photo-permis.jpg',{type:'image/jpeg'})),'image/jpeg',.92)};
}
function photoScan(cid){const lab=$('#scanlab')?.value||'Permis recto';camera('Photographier : '+lab,f=>f?addScans(cid,[f],lab):openClient(cid))}

/* --- Lecture automatique (OCR) du permis --- */
let _tess=null;
function loadTess(){return _tess||(_tess=new Promise((res,rej)=>{if(window.Tesseract)return res();const s=document.createElement('script');
 s.src='https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js';s.onload=res;
 s.onerror=()=>{_tess=null;rej(new Error('lecture automatique indisponible (connexion internet requise)'))};document.head.appendChild(s)}))}
async function ocr(src,onProg){await loadTess();const r=await Tesseract.recognize(src,'fra',{logger:m=>{if(m.status==='recognizing text')onProg?.(m.progress)}});return r.data.text}
/* Permis suisse / UE : 1. Nom  2. Prénom  3. Naissance  4a. Délivré  4b. Expire  4c. Autorité  5. N° */
function parsePermis(txt){
 const L=txt.split(/\n/).map(s=>s.trim()).filter(Boolean),out={};
 const get=n=>{for(const l of L){const m=l.match(new RegExp('^\\W{0,3}'+n+'\\s*[.,:]\\s*(.+)$','i'));if(m)return m[1].trim()}return''};
 const date=s=>{const m=String(s).match(/(\d{2})\s*[.\/-]\s*(\d{2})\s*[.\/-]\s*(\d{4})/);return m?`${m[3]}-${m[2]}-${m[1]}`:''};
 const nameC=s=>s.replace(/[^A-Za-zÀ-ÿ' -]/g,'').trim().toLowerCase().replace(/(^|[\s'-])\S/g,x=>x.toUpperCase());
 out.nom=nameC(get('1'));out.prenom=nameC(get('2'));out.naissance=date(get('3'));
 const m4b=txt.match(/4\s*b\s*[.,:]?\s*(\d{2}\s*[.\/-]\s*\d{2}\s*[.\/-]\s*\d{4})/i);out.permisExpire=date(m4b?m4b[1]:get('4\\s*b'));out.permisPays=get('4\\s*c').replace(/[^A-Za-zÀ-ÿ0-9 .-]/g,'').trim();
 out.permis=get('5').split(/\s{2,}/)[0].replace(/[^A-Za-z0-9.\/-]/g,'');
 Object.keys(out).forEach(k=>{if(!out[k])delete out[k]});return out}

/* --- Nouveau client à partir du permis --- */
function scanNouveauClient(){
 modal(`<h2>Nouveau client par scan du permis</h2>
 <p class="muted small" style="margin-top:-6px">Photographiez le <b>recto</b> du permis ou choisissez le fichier de votre scanner. L’outil lit le nom, le prénom, la date de naissance et le n° de permis, puis vous vérifiez avant d’enregistrer.</p>
 <div style="display:flex;gap:10px;flex-wrap:wrap"><button class="primary" onclick="camera('Photographier le recto du permis',f=>f?traiterScanClient(f):scanNouveauClient())">📷 Photographier avec la caméra</button>
 <div class="drop" id="drop" style="flex:1">📄 Glissez le fichier ici ou <u>cliquez pour choisir</u><input type="file" id="scanfile" accept="image/*" hidden></div></div>
 <div class="actions"><button onclick="closeModal()">Annuler</button></div>`);
 const dz=$('#drop'),fi=$('#scanfile');dz.onclick=()=>fi.click();fi.onchange=()=>fi.files[0]&&traiterScanClient(fi.files[0]);
 dz.ondragover=e=>{e.preventDefault();dz.classList.add('over')};dz.ondragleave=()=>dz.classList.remove('over');
 dz.ondrop=e=>{e.preventDefault();dz.classList.remove('over');e.dataTransfer.files[0]&&traiterScanClient(e.dataTransfer.files[0])}}
async function traiterScanClient(file){
 if(!file.type.startsWith('image/')){alert('Pour la lecture automatique, utilisez une image (JPG/PNG). Un PDF peut être ajouté ensuite dans la fiche client.');return}
 const data=await compress(file);
 modal(`<h2>Lecture du permis…</h2><img src="${data}" style="max-width:100%;max-height:320px;display:block;margin:auto;border-radius:8px"><p id="ocrp" class="muted" style="text-align:center">Chargement du module de lecture…</p>`);
 let fields={},err='';
 try{const txt=await ocr(data,p=>{const e=$('#ocrp');if(e)e.textContent='Lecture en cours… '+Math.round(p*100)+' %'});fields=parsePermis(txt)}catch(e){err=e.message}
 const n=Object.keys(fields).length;
 const info=err?`<div class="box warn small">La lecture automatique n’a pas fonctionné (${esc(err)}). Saisissez les informations à la main ; le scan sera quand même enregistré.</div>`
  :n?`<div class="box ok small">✔ ${n} information(s) lue(s) automatiquement. <b>Vérifiez-les</b> et complétez l’adresse et le téléphone.</div>`
  :`<div class="box warn small">Rien n’a pu être lu (photo floue, reflet ou cadrage ?). Saisissez à la main, ou annulez et reprenez la photo.</div>`;
 openForm('clients',null,fields,{title:'Nouveau client — vérifiez les informations',header:`<div style="display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap;margin-bottom:10px"><img src="${data}" style="width:260px;max-width:100%;border-radius:6px;border:1px solid var(--line)"><div style="flex:1;min-width:200px">${info}</div></div>`,
  onSaved:async cid=>{await enregistre();await DB.put({id:uid(),clientId:cid,label:'Permis recto',type:'image/jpeg',nom:file.name,data,date:new Date().toISOString()});await syncScanCount(cid);openClient(cid);toast('Client créé avec son permis')}})}
async function lireScan(sid,cid){const s=await DB.get(sid);if(!s||s.type==='application/pdf')return;
 modal(`<h2>Lecture du permis…</h2><img src="${s.data}" style="max-width:100%;max-height:300px;display:block;margin:auto"><p id="ocrp" class="muted" style="text-align:center">Chargement…</p>`);
 try{const f=parsePermis(await ocr(s.data,p=>{const e=$('#ocrp');if(e)e.textContent='Lecture en cours… '+Math.round(p*100)+' %'}));
  openForm('clients',cid,f,{title:'Compléter la fiche depuis le permis',header:`<div class="box ${Object.keys(f).length?'ok':'warn'} small">${Object.keys(f).length?'Les champs vides ont été complétés avec ce qui a été lu sur le permis. Vérifiez avant d’enregistrer.':'Rien n’a pu être lu sur ce scan.'}</div>`,onSaved:()=>openClient(cid)})}
 catch(e){alert('Lecture impossible : '+e.message);openClient(cid)}}

async function syncScanCount(cid){const c=byId('clients',cid);if(c){c.scans=(await DB.ofClient(cid)).length;render()}}
async function delScan(sid,cid){if(!confirm('Supprimer ce scan ?'))return;try{await DB.del(sid);await syncScanCount(cid)}catch(e){alert('Erreur : '+e.message)}openClient(cid)}
async function viewScan(sid){const s=await DB.get(sid);if(!s)return;
 if(s.type==='application/pdf'){window.open(s.data,'_blank','noopener');return}
  modal(`<h2>${esc(s.label)}</h2><img class="lightbox" src="${s.data}"><div class="actions"><button onclick="openClient('${s.clientId}')">← Retour</button></div>`,true)}

/* ============ Fiches détaillées ============ */
async function openClient(id){const c=byId('clients',id);if(!c)return;
 const scans=await DB.ofClient(id);
 const locs=S.locations.filter(l=>l.clientId===id).sort((a,b)=>ts(b.debut)-ts(a.debut));
 const cs=S.contraventions.filter(x=>{const r=rapprocher(x);return r.loc&&r.loc.clientId===id});
 const exp=c.permisExpire&&c.permisExpire<today();
 modal(`<h2>${esc(cName(c))}</h2>
 <div class="grid2"><dl class="info">
  <dt>Naissance</dt><dd>${fmtD(c.naissance)}</dd><dt>Adresse</dt><dd>${esc(c.adresse)}<br>${esc(c.npa)} ${esc(c.ville)} ${esc(c.pays)}</dd>
  <dt>Téléphone</dt><dd>${esc(c.tel)||'—'}</dd><dt>E-mail</dt><dd>${esc(c.email)||'—'}</dd></dl>
  <dl class="info"><dt>N° permis</dt><dd>${esc(c.permis)||'<span class="pill bad">manquant</span>'}</dd><dt>Délivré par</dt><dd>${esc(c.permisPays)||'—'}</dd>
  <dt>Valable jusqu’au</dt><dd>${fmtD(c.permisExpire)} ${exp?'<span class="pill bad">expiré</span>':''}</dd><dt>Nationalité</dt><dd>${esc(c.nationalite)||'—'}</dd></dl></div>
 <h3>Scans du permis de conduire (${scans.length})</h3>
 <div class="scans">${scans.map(s=>`<div class="scan">${s.type==='application/pdf'?`<div class="pdf" onclick="viewScan('${s.id}')">PDF</div>`:`<img src="${s.data}" onclick="viewScan('${s.id}')">`}
  <div class="cap"><span>${esc(s.label)}</span><span>${s.type!=='application/pdf'?`<button class="sm" title="Lire le permis et compléter la fiche" onclick="lireScan('${s.id}','${id}')">🔍 Lire</button> `:''}<button class="sm danger" onclick="delScan('${s.id}','${id}')">✕</button></span></div></div>`).join('')}</div>
 <div style="display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap"><select id="scanlab" style="width:auto"><option>Permis recto</option><option>Permis verso</option><option>Pièce d’identité</option><option>Autre</option></select>
  <button class="primary" onclick="photoScan('${id}')">📷 Photographier</button>
  <div class="drop" id="drop" style="flex:1">📄 Glissez le scan ici ou <u>cliquez pour choisir</u> (image ou PDF)<input type="file" id="scanfile" accept="image/*,application/pdf" multiple hidden></div></div>
 <h3>Locations (${locs.length})</h3>${locs.length?`<table><tbody>${locs.map(l=>`<tr><td>${esc(vLabel(byId('vehicules',l.vehiculeId)))}</td><td>${fmtDT(l.debut)} → ${fmtDT(l.fin)}</td><td>${pill(LSTAT[locStatut(l)])}</td><td class="act"><button class="sm" onclick="docContrat('${l.id}')">📄 Contrat</button></td></tr>`).join('')}</tbody></table>`:'<p class="muted">Aucune location.</p>'}
 <h3>Contraventions (${cs.length})</h3>${cs.length?`<table><tbody>${cs.map(x=>`<tr><td>${fmtDT(x.dateHeure)}</td><td>${esc(x.motif||x.lieu)}</td><td class="num">${chf(x.montant)}</td><td>${pill(CSTAT[x.statut]||CSTAT.a_traiter)}</td><td class="act"><button class="sm" onclick="openContr('${x.id}')">Ouvrir</button></td></tr>`).join('')}</tbody></table>`:'<p class="muted">Aucune contravention.</p>'}
 <div class="actions"><button class="danger" onclick="del('clients','${id}')">Supprimer</button><button onclick="openForm('clients','${id}')">Modifier</button><button class="primary" onclick="closeModal()">Fermer</button></div>`,true);
 const dz=$('#drop'),fi=$('#scanfile');
 dz.onclick=()=>fi.click();fi.onchange=()=>addScans(id,[...fi.files]);
 dz.ondragover=e=>{e.preventDefault();dz.classList.add('over')};dz.ondragleave=()=>dz.classList.remove('over');
 dz.ondrop=e=>{e.preventDefault();dz.classList.remove('over');addScans(id,[...e.dataTransfer.files])};
}

function openContr(id){const c=byId('contraventions',id);if(!c)return;const r=rapprocher(c);
 let rap='';
 if(r.loc){const l=r.loc,cl=byId('clients',l.clientId),v=byId('vehicules',l.vehiculeId);
  rap=`<div class="box ok"><h4>✔ Conducteur responsable : ${esc(cName(cl))}</h4>
  <dl class="info small"><dt>Location</dt><dd>${fmtDT(l.debut)} → ${fmtDT(l.fin)} ${l.contrat?'· contrat '+esc(l.contrat):''}</dd><dt>Véhicule</dt><dd>${esc(vLabel(v))}</dd>
  <dt>Adresse</dt><dd>${esc(cl?.adresse)}, ${esc(cl?.npa)} ${esc(cl?.ville)}</dd><dt>Permis</dt><dd>${esc(cl?.permis)||'<span class="pill bad">manquant</span>'} · ${cl?.scans?`<span class="pill ok">${cl.scans} scan(s)</span>`:'<span class="pill warn">pas de scan</span>'}</dd></dl>
  <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="sm" onclick="openClient('${cl?.id}')">Fiche client</button>${r.type==='manuel'?`<button class="sm" onclick="assign('${id}','')">Annuler l’attribution manuelle</button>`:''}</div></div>`}
 else if(r.type==='conflit'){rap=`<div class="box bad"><h4>Plusieurs locations correspondent — choisissez le bon conducteur :</h4>${r.cands.map(l=>`<div style="margin:4px 0">${esc(cName(byId('clients',l.clientId)))} · ${fmtDT(l.debut)} → ${fmtDT(l.fin)} <button class="sm" onclick="assign('${id}','${l.id}')">Choisir</button></div>`).join('')}</div>`}
 else if(r.type==='hors'){const t=ts(c.dateHeure);const near=S.locations.filter(l=>r.vids.includes(l.vehiculeId)).sort((a,b)=>Math.min(Math.abs(ts(a.debut)-t),Math.abs(ts(a.fin)-t))-Math.min(Math.abs(ts(b.debut)-t),Math.abs(ts(b.fin)-t))).slice(0,3);
  rap=`<div class="box warn"><h4>Aucune location active au moment de l’infraction</h4><p class="small" style="margin:0 0 6px">Le véhicule était sous votre responsabilité (garage, déplacement interne…), ou les dates de location sont inexactes.</p>
  ${near.length?'<b class="small">Locations les plus proches :</b>'+near.map(l=>`<div class="small" style="margin:4px 0">${esc(cName(byId('clients',l.clientId)))} · ${fmtDT(l.debut)} → ${fmtDT(l.fin)} <button class="sm" onclick="assign('${id}','${l.id}')">Attribuer quand même</button></div>`).join(''):''}</div>`}
 else rap=`<div class="box bad"><h4>Plaque « ${esc(c.plaque)} » inconnue</h4><button class="sm" data-plaque="${esc(c.plaque)}" onclick="openForm('vehicules',null,{plaque:this.dataset.plaque})">Ajouter ce véhicule</button></div>`;
 modal(`<h2>Contravention ${c.reference?'· '+esc(c.reference):''}</h2>
 <div class="grid2"><dl class="info"><dt>Infraction</dt><dd><b>${fmtDT(c.dateHeure)}</b></dd><dt>Plaque</dt><dd>${esc(c.plaque)}</dd><dt>Lieu</dt><dd>${esc(c.lieu)||'—'}</dd><dt>Motif</dt><dd>${esc(c.motif)||'—'}</dd></dl>
 <dl class="info"><dt>Montant</dt><dd><b>${chf(c.montant)}</b></dd><dt>Autorité</dt><dd style="white-space:pre-line">${esc(c.autorite)||'—'}</dd><dt>Reçue le</dt><dd>${fmtD(c.recu)}</dd><dt>Délai</dt><dd>${fmtD(c.echeance)} ${delaiPill(c)}</dd></dl></div>
 ${rap}
 <h3>Statut</h3><div style="display:flex;gap:6px;flex-wrap:wrap">${Object.entries(CSTAT).map(([s,[t]])=>`<button class="sm ${c.statut===s?'primary':''}" onclick="setStatut('${id}','${s}')">${t}</button>`).join('')}</div>
 ${r.loc?`<h3>Documents</h3><div style="display:flex;gap:8px;flex-wrap:wrap"><button onclick="docDesignation('${id}')">📄 Lettre de désignation du conducteur</button><button onclick="docFacture('${id}')">🧾 Facture de refacturation au client</button></div>`:''}
 ${c.notes?`<h3>Notes</h3><p style="white-space:pre-line">${esc(c.notes)}</p>`:''}
 <div class="actions" style="margin-top:18px"><button class="danger" onclick="del('contraventions','${id}')">Supprimer</button><button onclick="openForm('contraventions','${id}')">Modifier</button><button class="primary" onclick="closeModal()">Fermer</button></div>`,true)}
function assign(id,lid){const c=byId('contraventions',id);c.locationId=lid;save();render();openContr(id);toast(lid?'Attribuée':'Attribution retirée')}
function setStatut(id,s){byId('contraventions',id).statut=s;save();render();openContr(id)}
function delaiPill(c){if(['paye','classe'].includes(c.statut)||!c.echeance)return'';const d=daysTo(c.echeance);
 if(d<0)return`<span class="pill bad">dépassé</span>`;if(d<=7)return`<span class="pill warn">J-${d}</span>`;return''}

/* ============ Documents imprimables ============ */
function entete(){const p=S.params;return`<div class="lettre-head"><img src="${LOGO}" alt="${esc(p.societe)}"><div class="coord"><b>${esc(p.societe)}</b><br>${esc(p.adresse)}<br>${esc(p.npa)} ${esc(p.ville)}${p.tel?'<br>Tél. '+esc(p.tel):''}${p.email?'<br>'+esc(p.email):''}</div></div>`}
function showDoc(html,title,extra='',retour='openContr(window._docC)'){modal(`<h2>${title}</h2>${extra}<div id="docbody">${html}</div><div class="actions" style="margin-top:14px"><button onclick="${retour}">← Retour</button><button class="primary" onclick="printDoc()">🖨 Imprimer / PDF</button></div>`,true)}
async function printDoc(){const p=$('#loc-print');p.innerHTML=$('#docbody').innerHTML;await Promise.all([...p.querySelectorAll('img')].map(i=>i.decode().catch(()=>{})));window.print()}
async function docDesignation(id,withScan=true){window._docC=id;const c=byId('contraventions',id),l=rapprocher(c).loc,cl=byId('clients',l.clientId),v=byId('vehicules',l.vehiculeId),p=S.params;
 const scans=withScan?(await DB.ofClient(cl.id)).filter(s=>s.type!=='application/pdf'):[];
 const html=`<div class="doc">${entete()}
 <div class="addr" style="white-space:pre-line">${esc(c.autorite)||'Autorité compétente'}</div>
 <p>${esc(p.ville)}, le ${new Date().toLocaleDateString('fr-CH',{day:'numeric',month:'long',year:'numeric'})}</p>
 <p><b>Concerne : désignation du conducteur — réf. ${esc(c.reference)||'—'}</b><br>Véhicule ${esc(v?.plaque)} · infraction du ${fmtDT(c.dateHeure)}</p>
 <p>Madame, Monsieur,</p>
 <p>Nous accusons réception de l’avis de contravention cité en référence concernant le véhicule immatriculé <b>${esc(v?.plaque)}</b> (${esc([v?.marque,v?.modele].filter(Boolean).join(' '))}), pour l’infraction commise le ${fmtDT(c.dateHeure)}${c.lieu?' à '+esc(c.lieu):''}${c.motif?' (« '+esc(c.motif)+' »)':''}.</p>
 <p>Ce véhicule, propriété de notre entreprise, était loué au moment des faits. Nous vous communiquons ci-dessous les coordonnées du locataire et conducteur :</p>
 <table><tr><td>Nom, prénom</td><td><b>${esc(cl.nom)} ${esc(cl.prenom)}</b></td></tr><tr><td>Date de naissance</td><td>${fmtD(cl.naissance)}</td></tr>
 ${cl.nationalite?`<tr><td>Nationalité</td><td>${esc(cl.nationalite)}</td></tr>`:''}
 <tr><td>Adresse</td><td>${esc(cl.adresse)}, ${esc(cl.npa)} ${esc(cl.ville)}${cl.pays?', '+esc(cl.pays):''}</td></tr>
 <tr><td>Permis de conduire n°</td><td>${esc(cl.permis)||'—'}${cl.permisPays?' ('+esc(cl.permisPays)+')':''}</td></tr>
 <tr><td>Période de location</td><td>du ${fmtDT(l.debut)} au ${fmtDT(l.fin)}${l.contrat?' — contrat n° '+esc(l.contrat):''}</td></tr></table>
 <p>Nous vous prions de bien vouloir adresser la contravention directement à la personne susmentionnée.${scans.length?' Vous trouverez en annexe une copie de son permis de conduire.':''}</p>
 <p>En vous remerciant de votre compréhension, nous vous prions d’agréer, Madame, Monsieur, nos salutations distinguées.</p>
 <p style="margin-top:40px">${esc(p.signataire)||''}<br>${esc(p.societe)}</p>
 ${scans.length?`<div class="annex pagebreak"><h3>Annexe — copie du permis de conduire de ${esc(cName(cl))}</h3>${scans.map(s=>`<p class="small">${esc(s.label)}</p><img src="${s.data}">`).join('')}</div>`:''}</div>`;
 const all=await DB.ofClient(cl.id);
 showDoc(html,'Lettre de désignation du conducteur',all.length?`<label class="small"><input type="checkbox" style="width:auto" ${withScan?'checked':''} onchange="docDesignation('${id}',this.checked)"> Joindre la copie du permis (${all.filter(s=>s.type!=='application/pdf').length} image(s))</label>`:`<div class="box warn small">Aucun scan du permis pour ce client — <button class="link" onclick="openClient('${cl.id}')">ajouter un scan</button></div>`)}
function montantsFacture(c,p=S.params){const am=Number(c.montant)||0,fa=Number(p.fraisAdmin)||0,taux=Number(p.tauxTVA)||0,surTout=p.baseTVA==='total',
 base=surTout?am+fa:fa,tva=Math.round(base*taux/100*20)/20;return{am,fa,taux,surTout,base,tva,ht:am+fa,tot:am+fa+tva}}
function docFacture(id){window._docC=id;const c=byId('contraventions',id),l=rapprocher(c).loc,cl=byId('clients',l.clientId),v=byId('vehicules',l.vehiculeId),p=S.params;
 const m=montantsFacture(c,p),fa=m.fa,tot=m.tot,num='F-'+new Date().getFullYear()+'-'+id.slice(-5).toUpperCase();
 const ech=new Date(Date.now()+(Number(p.delaiFacture)||30)*864e5).toLocaleDateString('fr-CH');
 showDoc(`<div class="doc">${entete()}
 <div class="addr">${esc(cl.prenom)} ${esc(cl.nom)}<br>${esc(cl.adresse)}<br>${esc(cl.npa)} ${esc(cl.ville)}${cl.pays?'<br>'+esc(cl.pays):''}</div>
 <p>${esc(p.ville)}, le ${new Date().toLocaleDateString('fr-CH',{day:'numeric',month:'long',year:'numeric'})}</p>
 <h3 style="margin:0">Facture n° ${num}</h3><p>Refacturation d’une contravention reçue pour le véhicule <b>${esc(v?.plaque)}</b> loué du ${fmtDT(l.debut)} au ${fmtDT(l.fin)}${l.contrat?' (contrat n° '+esc(l.contrat)+')':''}.</p>
 <table class="lines" style="width:100%"><tr><td>Contravention ${esc(c.reference)} du ${fmtDT(c.dateHeure)}${c.lieu?' — '+esc(c.lieu):''}${c.motif?'<br><span class="small">'+esc(c.motif)+'</span>':''}</td><td style="text-align:right">${chf(c.montant)}</td></tr>
 ${fa?`<tr><td>Frais de traitement administratif</td><td style="text-align:right">${chf(fa)}</td></tr>`:''}
 ${m.taux?`<tr><td>Sous-total hors TVA</td><td style="text-align:right">${chf(m.ht)}</td></tr>
 <tr><td>TVA ${m.taux.toLocaleString('fr-CH')} %${m.surTout?'':' sur les frais administratifs'} (sur ${chf(m.base)})${m.surTout?'':'<br><span class="small">Montant de l’amende : hors champ de la TVA</span>'}</td><td style="text-align:right">${chf(m.tva)}</td></tr>`:''}
 <tr><td><b>Total à payer${m.taux?' TTC':''}</b></td><td style="text-align:right"><b>${chf(tot)}</b></td></tr></table>
 <p>Payable jusqu’au <b>${ech}</b>${p.iban?` sur le compte IBAN <b>${esc(p.iban)}</b> (${esc(p.societe)})`:''}, avec la mention « ${num} ».</p>${p.numTVA?`<p class="small">N° TVA : ${esc(p.numTVA)}</p>`:''}
 <p>Conformément à votre contrat de location, les amendes et frais liés à l’utilisation du véhicule pendant la location sont à la charge du locataire.</p>
 <p style="margin-top:30px">Avec nos meilleures salutations,<br>${esc(p.signataire)||''}<br>${esc(p.societe)}</p></div>`,'Facture au client')}
/* ============ Contrat de location (modèle Word du garage) ============ */
function dureeLoc(d,f){const h=Math.round((ts(f)-ts(d))/36e5);if(!(h>0))return'';const j=Math.floor(h/24),r=h%24;return[j?j+(j>1?' jours':' jour'):'',r?r+' h':''].filter(Boolean).join(' ')}
function docContrat(id){const l=byId('locations',id);if(!l)return;const c=byId('clients',l.clientId)||{},v=byId('vehicules',l.vehiculeId)||{},p=S.params;
 const jour=x=>x?fmtD(x.slice(0,10)):'…../…../………',heure=x=>x?x.slice(11,16).replace(':',' h '):'… h …',val=x=>esc(x??''),boite='<span class="coche"></span>';
 const prix=l.prix!==''&&l.prix!=null?chf(l.prix):'CHF ……………';
 showDoc(`<div class="doc contrat"><style>@page{size:A4;margin:0}</style>
 <div class="c-tete"><img src="${LOGO}" alt="Neo Carrosserie"><div><b>Neo Carrosserie Sàrl</b><br>Atelier mécanique - Carrosserie - Location<br>${esc(p.adresse||'Chemin de St-Triphon 22')}<br>${esc(p.npa||'1860')} ${esc(p.ville||'Aigle')}<br>www.neo-carrosserie.ch<br>Tél. ${esc(p.tel||'+41 21 533 56 56')}</div></div>
 <h1>CONTRAT DE LOCATION de véhicule</h1>
 ${l.contrat?`<p class="c-num">Contrat n° <b>${val(l.contrat)}</b></p>`:''}
 <p><b>DU</b> ${jour(l.debut)} à ${heure(l.debut)} &nbsp; <b>AU</b> ${jour(l.fin)} à ${heure(l.fin)} &nbsp; <b>Lieu</b> ${esc(p.ville||'Aigle')}</p>
 <table class="c-t"><tr><th>LOCATAIRE</th><th>VÉHICULE</th><th>LOCATION</th></tr><tr class="c-haut">
  <td>Locataire : <b>${esc(cName(c))}</b><br>Date de naissance : ${c.naissance?fmtD(c.naissance):''}<br>Tél. : ${val(c.tel)}<br>Adresse : ${val(c.adresse)}<br>${val(c.npa)} ${val(c.ville)}${c.pays&&!/^suisse$/i.test(c.pays)?' '+val(c.pays):''}</td>
  <td>Marque / modèle : <b>${esc([v.marque,v.modele].filter(Boolean).join(' '))}</b><br>${v.couleur?'Couleur : '+val(v.couleur)+'<br>':''}N° plaque : <b>${val(v.plaque)}</b></td>
  <td>Début : ${l.debut?fmtDT(l.debut):''}<br>Fin : ${l.fin?fmtDT(l.fin):''}<br>Prix total : <b>${prix}</b><br>Durée : ${dureeLoc(l.debut,l.fin)}${l.caution!==''&&l.caution!=null?'<br>Caution : '+chf(l.caution):''}</td></tr></table>
 <table class="c-t"><tr><th colspan="5"><span class="coche">✔</span> Conducteur identique au locataire &nbsp; &nbsp; CONDUCTEURS</th></tr>
  <tr><td><b>Prénom</b></td><td><b>Nom</b></td><td><b>Date de naissance</b></td><td><b>N° de permis</b></td><td><b>Date d’obtention</b></td></tr>
  <tr class="c-ligne"><td>${val(c.prenom)}</td><td>${val(c.nom)}</td><td>${c.naissance?fmtD(c.naissance):''}</td><td>${val(c.permis)}</td><td></td></tr>
  <tr class="c-ligne"><td></td><td></td><td></td><td></td><td></td></tr></table>
 <table class="c-t"><tr><th colspan="2">DÉPART</th></tr><tr><td class="c-lib">Km compteur</td><td>${val(l.kmDepart)}</td></tr><tr><td class="c-lib">Carburant</td><td>PLEIN</td></tr>
  <tr><td class="c-lib">Le client - commentaires</td><td class="c-lib">Le loueur - commentaires</td></tr><tr class="c-com"><td></td><td></td></tr></table>
 <h2>Location :</h2>
 <p>Loyer de base pour &nbsp; ${boite} demi-journée ; &nbsp; ${boite} 24 heures ; &nbsp; ${boite} ……… journées. &nbsp; <b>${prix}</b><br>
 Km supplémentaires CHF 0.50 &nbsp; &nbsp; Autres coûts (matériel, etc.) : CHF ……………<br>${boite} Comprend …………… km &nbsp; &nbsp; ${boite} Kilométrage illimité</p>
 <h2>Franchise en cas de sinistre</h2>
 <p>Assurance RC CHF 500.- &nbsp; &nbsp; RC (moins de 25 ans) CHF 1000.- &nbsp; &nbsp; Casco partielle CHF 0.- &nbsp; &nbsp; Casco collision CHF 2000.-</p>
 <h2>Dispositions contractuelles générales et for :</h2>
 <p>Le client déclare avoir pris connaissance des dispositions contractuelles, de la mention du for et reconnaître leurs aspects contraignants.</p>
 <table class="c-t"><tr><td><b>Lieu</b></td><td><b>Date</b></td><td><b>Bailleur</b></td><td><b>Lu et approuvé par le locataire</b></td></tr>
  <tr class="c-sign"><td>${esc(p.ville||'Aigle')}</td><td>${new Date().toLocaleDateString('fr-CH')}</td><td></td><td></td></tr></table>
 <p class="c-pied"><b>Remarque concernant l’encaissement</b> &nbsp; ${boite} en espèces, &nbsp; ${boite} par TWINT, &nbsp; ${boite} par carte bancaire / crédit<br>${boite} A &nbsp; ${boite} P <span class="c-total">Prix total de la location : <b>${prix}</b></span></p>
 </div>`,'Contrat de location','<p class="small muted">« Imprimer / PDF », puis choisir « Enregistrer au format PDF » comme imprimante.</p>','closeModal()')}

/* ============ Vues ============ */
let VIEW='dash',Q={},F={};
const VIEWS=[['dash','Tableau de bord'],['contraventions','Contraventions'],['locations','Locations'],['clients','Clients'],['vehicules','Véhicules'],['banque','Rapprochement bancaire'],['bexio','Connexion Bexio'],['params','Réglages']];
function go(v){VIEW=v;render();window.scrollTo(0,0)}
function renderNav(){const n=S.contraventions.filter(c=>c.statut==='a_traiter').length;
 $('#loc-nav').innerHTML=VIEWS.map(([k,t])=>`<button class="${VIEW===k?'active':''}" onclick="go('${k}')">${t}${k==='contraventions'&&n?`<span class="nb">${n}</span>`:''}</button>`).join('')}
function searchBox(k,ph){return`<input class="search" placeholder="${ph}" value="${esc(Q[k]||'')}" oninput="Q['${k}']=this.value;renderBody()">`}
const match=(k,...vals)=>{const q=(Q[k]||'').toLowerCase().trim();return!q||vals.join(' ').toLowerCase().includes(q)};
function render(){renderNav();const V=$('#loc-view');
 const heads={dash:['Tableau de bord',''],
  contraventions:['Contraventions',`${searchBox('contraventions','Rechercher (plaque, client, réf.)…')}<select style="width:auto" onchange="F.cs=this.value;renderBody()"><option value="">Tous statuts</option>${Object.entries(CSTAT).map(([s,[t]])=>`<option value="${s}" ${F.cs===s?'selected':''}>${t}</option>`).join('')}</select><button class="primary" onclick="openForm('contraventions')">+ Contravention</button>`],
  locations:['Locations',`${searchBox('locations','Rechercher…')}<select style="width:auto" onchange="F.ls=this.value;renderBody()"><option value="">Toutes</option>${Object.entries(LSTAT).map(([s,[t]])=>`<option value="${s}" ${F.ls===s?'selected':''}>${t}</option>`).join('')}</select><button class="primary" onclick="openForm('locations')">+ Location</button>`],
  clients:['Clients',`${searchBox('clients','Rechercher…')}<button onclick="openForm('clients')">+ Client</button><button class="primary" onclick="scanNouveauClient()">📷 Nouveau client par scan du permis</button>`],
  vehicules:['Véhicules',`${searchBox('vehicules','Rechercher…')}<button class="primary" onclick="openForm('vehicules')">+ Véhicule</button>`],
  banque:['Rapprochement bancaire des factures',''],bexio:['Connexion Bexio',''],
  params:['Réglages','']};
 const[h,t]=heads[VIEW];V.innerHTML=`<div class="head"><h2>${h}</h2><div class="tools">${t}</div></div><div id="body"></div>`;renderBody()}
function renderBody(){$('#body').innerHTML=({dash,contraventions:vContr,locations:vLocs,clients:vClients,vehicules:vVehs,banque:vBanque,bexio:vBexio,params:vParams})[VIEW]()}
function aDefinir(titre,points){return`<div class="box info"><h4>🚧 Module en préparation : à définir avec Adri</h4><p class="small" style="margin:0">Cette page est réservée. Son fonctionnement exact sera mis en place après validation avec Adri.</p></div>
 <div class="card"><h3 style="margin-top:0">${titre}</h3><ul style="margin:0;padding-left:20px;line-height:1.8">${points.map(p=>`<li>${p}</li>`).join('')}</ul></div>`}
function vBanque(){return aDefinir('Ce que le module pourra faire',[
 'Importer le relevé bancaire (fichier <b>camt.053</b> / ISO 20022 ou CSV exporté depuis l’e-banking)',
 'Retrouver automatiquement les paiements des factures de refacturation (n° de facture <b>F-AAAA-XXXXX</b>, référence QR, montant, nom du client)',
 'Marquer les contraventions comme <b>Payée / remboursée</b> une fois le paiement trouvé',
 'Lister les factures impayées et les paiements non identifiés',
 '<span class="muted">Points à valider avec Adri : banque utilisée, format du relevé, factures QR, lien avec la comptabilité Bexio</span>'])}
function vBexio(){return aDefinir('Ce que le module pourra faire',[
 'Connecter l’outil à votre compte <b>Bexio</b> (connexion sécurisée par jeton d’accès Bexio)',
 'Créer automatiquement dans Bexio les <b>factures de refacturation</b> des contraventions (amende + frais administratifs)',
 'Synchroniser les <b>clients</b> (contacts Bexio) avec la liste des locataires',
 'Récupérer le statut <b>payé / impayé</b> des factures depuis Bexio',
 '<span class="muted">Points à valider avec Adri : compte Bexio et droits d’accès, comptes comptables, TVA, numérotation des factures</span>'])}
const tbl=(heads,rows,emptyMsg)=>rows.length?`<div class="tablewrap"><table><thead><tr>${heads.map(h=>`<th class="${h.startsWith('#')?'num':''}">${h.replace('#','')}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`:`<div class="card empty">${emptyMsg}</div>`;

function dash(){
 if(!S.vehicules.length&&!S.clients.length&&!S.contraventions.length)return`<div class="card empty"><h3 style="color:var(--ink)">Bienvenue 👋</h3><p>Commencez par ajouter vos véhicules et vos clients, puis saisissez les locations.<br>Chaque contravention reçue est automatiquement rapprochée du conducteur grâce à la plaque et à l’heure de l’infraction.</p>
  <p><button class="primary" onclick="go('vehicules');openForm('vehicules')">+ Ajouter un véhicule</button></p></div>`;
 const cs=S.contraventions,aT=cs.filter(c=>c.statut==='a_traiter'),enCours=S.locations.filter(l=>locStatut(l)==='en_cours');
 const nonRap=cs.filter(c=>!['paye','classe'].includes(c.statut)&&!rapprocher(c).loc);
 const aRec=cs.filter(c=>c.statut==='refacture').reduce((s,c)=>s+montantsFacture(c).tot,0);
 const urg=cs.filter(c=>!['paye','classe'].includes(c.statut)&&c.echeance&&daysTo(c.echeance)<=7).sort((a,b)=>a.echeance.localeCompare(b.echeance));
 const kpi=(l,v,go_,col='')=>`<div class="card kpi ${go_?'click':''}" ${go_?`onclick="${go_}"`:''}><div class="l">${l}</div><div class="v" style="color:${col}">${v}</div></div>`;
 return`<div class="kpis">${kpi('Contraventions à traiter',aT.length,"F.cs='a_traiter';go('contraventions')",aT.length?'var(--bad)':'')}
 ${kpi('Sans conducteur identifié',nonRap.length,"go('contraventions')",nonRap.length?'var(--warn)':'')}
 ${kpi('Montant à encaisser (refacturé)',chf(aRec),"F.cs='refacture';go('contraventions')")}
 ${kpi('Locations en cours',enCours.length,"F.ls='en_cours';go('locations')")}</div>
 <div class="grid2"><div><h3>⏰ Délais dans les 7 jours</h3>${tbl(['Délai','Plaque','Conducteur','#Montant'],urg.map(c=>`<tr style="cursor:pointer" onclick="openContr('${c.id}')"><td>${fmtD(c.echeance)} ${delaiPill(c)}</td><td>${esc(c.plaque)}</td><td>${rapLabel(rapprocher(c))}</td><td class="num">${chf(c.montant)}</td></tr>`),'Aucun délai urgent 👍')}</div>
 <div><h3>🚗 Véhicules actuellement loués</h3>${tbl(['Véhicule','Client','Retour prévu'],enCours.map(l=>`<tr><td>${esc(vLabel(byId('vehicules',l.vehiculeId)))}</td><td>${esc(cName(byId('clients',l.clientId)))}</td><td>${fmtDT(l.fin)}</td></tr>`),'Aucune location en cours')}</div></div>`}

function vContr(){const rows=[...S.contraventions].sort((a,b)=>ts(b.dateHeure)-ts(a.dateHeure)).filter(c=>(!F.cs||c.statut===F.cs)).map(c=>({c,r:rapprocher(c)}))
 .filter(({c,r})=>match('contraventions',c.plaque,normPlate(c.plaque),c.reference,c.lieu,c.motif,c.autorite,r.loc?cName(byId('clients',r.loc.clientId)):''))
 .map(({c,r})=>`<tr><td>${fmtDT(c.dateHeure)}</td><td><b>${esc(c.plaque)}</b></td><td>${esc(c.motif)||''}<div class="small muted">${esc(c.lieu)}${c.reference?' · réf. '+esc(c.reference):''}</div></td><td class="num">${chf(c.montant)}</td><td>${fmtD(c.echeance)} ${delaiPill(c)}</td><td>${rapLabel(r)}</td><td>${pill(CSTAT[c.statut]||CSTAT.a_traiter)}</td><td class="act"><button class="sm primary" onclick="openContr('${c.id}')">Traiter</button></td></tr>`);
 return tbl(['Infraction','Plaque','Motif / lieu','#Montant','Délai','Conducteur','Statut',''],rows,S.contraventions.length?'Aucun résultat':'Aucune contravention. Cliquez sur « + Contravention » quand vous en recevez une.')}

function vLocs(){const rows=[...S.locations].sort((a,b)=>ts(b.debut)-ts(a.debut)).filter(l=>!F.ls||locStatut(l)===F.ls).filter(l=>{const v=byId('vehicules',l.vehiculeId),c=byId('clients',l.clientId);return match('locations',v?.plaque,v?.marque,v?.modele,cName(c),l.contrat)})
 .map(l=>{const v=byId('vehicules',l.vehiculeId),c=byId('clients',l.clientId),n=S.contraventions.filter(x=>rapprocher(x).loc?.id===l.id).length;
  return`<tr><td>${esc(l.contrat)||'—'}</td><td>${esc(vLabel(v))}</td><td><button class="link" onclick="openClient('${c?.id}')">${esc(cName(c))}</button>${c&&!c.scans?' <span class="pill warn" title="Pas de scan du permis">permis ?</span>':''}</td><td>${fmtDT(l.debut)}</td><td>${fmtDT(l.fin)}</td><td>${pill(LSTAT[locStatut(l)])}</td><td class="num">${n?`<span class="pill bad">${n}</span>`:'0'}</td><td class="num">${l.prix!==''&&l.prix!=null?chf(l.prix):'—'}</td>
  <td class="act"><button class="sm primary" onclick="docContrat('${l.id}')">📄 Contrat</button> <button class="sm" onclick="openForm('locations','${l.id}')">Modifier</button> <button class="sm danger" onclick="del('locations','${l.id}')">✕</button></td></tr>`});
 return tbl(['Contrat','Véhicule','Client','Début','Fin','Statut','#Amendes','#Prix',''],rows,'Aucune location.')}

function vClients(){const rows=[...S.clients].sort((a,b)=>cName(a).localeCompare(cName(b))).filter(c=>match('clients',cName(c),c.tel,c.email,c.permis,c.ville))
 .map(c=>{const nl=S.locations.filter(l=>l.clientId===c.id).length,cs=S.contraventions.filter(x=>rapprocher(x).loc?.clientId===c.id);
  return`<tr><td><button class="link" onclick="openClient('${c.id}')"><b>${esc(cName(c))}</b></button><div class="small muted">${esc(c.npa)} ${esc(c.ville)}</div></td><td>${esc(c.tel)}<div class="small muted">${esc(c.email)}</div></td><td>${esc(c.permis)||'<span class="pill bad">manquant</span>'}${c.permisExpire&&c.permisExpire<today()?' <span class="pill bad">expiré</span>':''}</td><td>${c.scans?`<span class="pill ok">✔ ${c.scans}</span>`:'<span class="pill warn">aucun</span>'}</td><td class="num">${nl}</td><td class="num">${cs.length?`${cs.length} · ${chf(cs.reduce((s,x)=>s+(Number(x.montant)||0),0))}`:'0'}</td><td class="act"><button class="sm" onclick="openClient('${c.id}')">Fiche</button></td></tr>`});
 return tbl(['Client','Contact','N° permis','Scan permis','#Locations','#Contraventions',''],rows,'Aucun client.')}

function vVehs(){const rows=[...S.vehicules].sort((a,b)=>a.plaque.localeCompare(b.plaque)).filter(v=>match('vehicules',v.plaque,normPlate(v.plaque),v.marque,v.modele,v.couleur))
 .map(v=>{const cur=S.locations.find(l=>l.vehiculeId===v.id&&locStatut(l)==='en_cours'),nl=S.locations.filter(l=>l.vehiculeId===v.id).length,nc=S.contraventions.filter(c=>normPlate(c.plaque)===normPlate(v.plaque)).length;
  return`<tr><td><b>${esc(v.plaque)}</b></td><td>${esc([v.marque,v.modele].filter(Boolean).join(' '))}<div class="small muted">${esc(v.couleur)} ${esc(v.annee)}</div></td><td>${cur?`<span class="pill warn">Loué</span> <span class="small">${esc(cName(byId('clients',cur.clientId)))} jusqu’au ${fmtDT(cur.fin)}</span>`:'<span class="pill ok">Disponible</span>'}</td><td class="num">${nl}</td><td class="num">${nc}</td>
  <td class="act"><button class="sm" onclick="openForm('locations',null,{vehiculeId:'${v.id}'})">+ Location</button> <button class="sm" onclick="openForm('vehicules','${v.id}')">Modifier</button> <button class="sm danger" onclick="del('vehicules','${v.id}')">✕</button></td></tr>`});
 return tbl(['Plaque','Véhicule','État','#Locations','#Contraventions',''],rows,'Aucun véhicule.')}

function vParams(){const p=S.params,f=(k,l,t='text')=>`<label class="${t==='textarea'?'full':''}">${l}<input type="${t}" name="${k}" value="${esc(p[k])}" ${t==='number'?'step="any"':''}></label>`;
 return`<div class="card"><h3 style="margin-top:0">Votre entreprise (en-tête des documents)</h3><form id="pf" class="grid">${f('societe','Raison sociale')}${f('signataire','Signataire')}${f('adresse','Adresse')}${f('npa','NPA')}${f('ville','Localité')}${f('tel','Téléphone')}${f('email','E-mail')}${f('iban','IBAN (pour les factures)')}
 ${f('fraisAdmin','Frais administratifs refacturés par amende (CHF)','number')}${f('delaiFacture','Délai de paiement des factures (jours)','number')}${f('tauxTVA','Taux de TVA (%) — 0 = sans TVA','number')}
 <label>TVA appliquée sur<select name="baseTVA"><option value="frais" ${p.baseTVA!=='total'?'selected':''}>Frais administratifs seulement</option><option value="total" ${p.baseTVA==='total'?'selected':''}>Amende + frais (total)</option></select></label>${f('numTVA','N° TVA (ex. CHE-123.456.789 TVA)')}${f('marge','Marge de rapprochement (minutes avant/après la location)','number')}
 <div class="actions full"><button class="primary">Enregistrer</button></div></form></div>
 <div class="card" style="margin-top:16px"><h3 style="margin-top:0">🗄 Données</h3>
 <p class="small muted" style="margin-top:-6px">Enregistrées sur le serveur, hors du dossier public, et partagées entre les comptes admin. Une sauvegarde est faite chaque jour de modification (14 gardées).</p>
 <div style="display:flex;gap:8px;flex-wrap:wrap"><button onclick="location.href=API+'backup'">⬇ Télécharger une copie (.sqlite)</button><button onclick="exportCSV()">⬇ Contraventions en CSV (Excel)</button>
 <button onclick="$('#impdb').click()">📂 Reprendre les données de l’ancien outil (.sqlite)</button><input type="file" id="impdb" accept=".sqlite,.db,.sqlite3" hidden onchange="importer(this.files[0])"></div></div>`}

/* ============ Import / export ============ */
function download(name,content,type){const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([content],{type}));a.download=name;document.body.appendChild(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove()},500)}
function exportCSV(){const q=v=>`"${String(v??'').replace(/^(?=[=+\-@\t])/,"'").replace(/"/g,'""')}"`;
 const rows=[['Date infraction','Plaque','Lieu','Motif','Montant','Autorité','Référence','Reçue','Délai','Statut','Conducteur','Adresse conducteur','Permis','Location début','Location fin','Contrat']];
 S.contraventions.forEach(c=>{const r=rapprocher(c),l=r.loc,cl=l?byId('clients',l.clientId):null;rows.push([fmtDT(c.dateHeure),c.plaque,c.lieu,c.motif,c.montant,c.autorite,c.reference,fmtD(c.recu),fmtD(c.echeance),(CSTAT[c.statut]||[''])[0],cl?cName(cl):RTYPE[r.type][0],cl?`${cl.adresse}, ${cl.npa} ${cl.ville}`:'',cl?.permis||'',l?fmtDT(l.debut):'',l?fmtDT(l.fin):'',l?.contrat||''])});
 download(`contraventions-${today()}.csv`,'﻿'+rows.map(r=>r.map(q).join(';')).join('\r\n'),'text/csv')}

/* ============ Démarrage ============ */
async function boot(){
 try{await charger();render()}
 catch(e){$('#loc-view').innerHTML=`<div class="box bad"><h4>Données indisponibles</h4>${esc(e.message)}</div>`}}
document.addEventListener('submit',e=>{if(e.target.id!=='pf')return;e.preventDefault();Object.assign(S.params,Object.fromEntries(new FormData(e.target)));save();render();toast('Paramètres enregistrés')});
/* au retour sur l'onglet, reprendre les modifications faites ailleurs */
document.addEventListener('visibilitychange',async()=>{if(document.visibilityState!=='visible'||!$('#loc-modal').hidden||/INPUT|SELECT|TEXTAREA/.test(document.activeElement?.tagName||''))return;
 try{await envois;await charger();render()}catch(e){}});
boot();
