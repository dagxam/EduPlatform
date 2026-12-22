const states={
  loading:document.getElementById('loadingState'),
  login:document.getElementById('loginState'),
  connect:document.getElementById('connectState'),
  forgotPassword:document.getElementById('forgotPasswordState'),
  resetPassword:document.getElementById('resetPasswordState'),
  studentCode:document.getElementById('studentCodeState'),
  studentSelect:document.getElementById('studentSelectState'),
  studentPin:document.getElementById('studentPinState'),
  setup:document.getElementById('setupState'),
  error:document.getElementById('serverErrorState')
};

let studentSession={code:'',className:'',students:[],selected:null};
let passwordResetToken='';

function normalizeHexColor(value){
  const color=String(value||'').trim().toLowerCase();
  return /^#[0-9a-f]{6}$/.test(color)?color:'#1d68f0';
}
function mixHex(colorA,colorB,weight=.5){
  const a=normalizeHexColor(colorA).slice(1),b=normalizeHexColor(colorB).slice(1);
  const w=Math.max(0,Math.min(1,Number(weight)));
  const ch=i=>Math.round(parseInt(a.slice(i,i+2),16)*(1-w)+parseInt(b.slice(i,i+2),16)*w).toString(16).padStart(2,'0');
  return '#'+ch(0)+ch(2)+ch(4);
}
let faviconBaseImagePromise=null;
function faviconBaseImage(){
  if(!faviconBaseImagePromise){
    faviconBaseImagePromise=new Promise((resolve,reject)=>{
      const image=new Image();
      image.onload=()=>resolve(image);
      image.onerror=reject;
      image.src='./favicon.png?v=4';
    });
  }
  return faviconBaseImagePromise;
}
function rgbToHsl(r,g,b){
  r/=255;g/=255;b/=255;
  const max=Math.max(r,g,b),min=Math.min(r,g,b),l=(max+min)/2,d=max-min;
  let h=0,s=0;
  if(d!==0){
    s=d/(1-Math.abs(2*l-1));
    if(max===r)h=((g-b)/d)%6;
    else if(max===g)h=(b-r)/d+2;
    else h=(r-g)/d+4;
    h*=60;if(h<0)h+=360;
  }
  return[h,s,l];
}
function hslToRgb(h,s,l){
  const cc=(1-Math.abs(2*l-1))*s,x=cc*(1-Math.abs(((h/60)%2)-1)),m=l-cc/2;
  let r=0,g=0,b=0;
  if(h<60)[r,g,b]=[cc,x,0];
  else if(h<120)[r,g,b]=[x,cc,0];
  else if(h<180)[r,g,b]=[0,cc,x];
  else if(h<240)[r,g,b]=[0,x,cc];
  else if(h<300)[r,g,b]=[x,0,cc];
  else[r,g,b]=[cc,0,x];
  return[Math.round((r+m)*255),Math.round((g+m)*255),Math.round((b+m)*255)];
}
function themeHsl(color){
  const hex=normalizeHexColor(color).slice(1);
  return rgbToHsl(parseInt(hex.slice(0,2),16),parseInt(hex.slice(2,4),16),parseInt(hex.slice(4,6),16));
}
async function applySchoolFavicon(color){
  const favicon=document.getElementById('siteFavicon');
  if(!favicon)return;
  favicon.setAttribute('href','./favicon.png?v=4');
  favicon.setAttribute('type','image/png');
  if(normalizeHexColor(color)==='#1d68f0')return;
  try{
    const image=await faviconBaseImage();
    const canvas=document.createElement('canvas');
    canvas.width=128;canvas.height=128;
    const ctx=canvas.getContext('2d',{willReadFrequently:true});
    if(!ctx)return;
    ctx.drawImage(image,0,0,128,128);
    const frame=ctx.getImageData(0,0,128,128),pixels=frame.data;
    const[targetHue,targetSat,targetLight]=themeHsl(color);
    for(let i=0;i<pixels.length;i+=4){
      if(pixels[i+3]<8)continue;
      const r=pixels[i],g=pixels[i+1],b=pixels[i+2];
      if(r>220&&g>220&&b>220){pixels[i]=255;pixels[i+1]=255;pixels[i+2]=255;continue}
      const[,sourceSat,sourceLight]=rgbToHsl(r,g,b);
      const light=Math.max(.12,Math.min(.88,targetLight+(sourceLight-.52)*1.18));
      const sat=Math.max(.25,Math.min(1,targetSat*.92+sourceSat*.08));
      const[nr,ng,nb]=hslToRgb(targetHue,sat,light);
      pixels[i]=nr;pixels[i+1]=ng;pixels[i+2]=nb;
    }
    ctx.putImageData(frame,0,0);
    favicon.setAttribute('href',canvas.toDataURL('image/png'));
  }catch{}
}
function applyBranding(branding=null){
  const color=normalizeHexColor(branding?.theme_color||'#1d68f0');
  document.documentElement.style.setProperty('--brand',color);
  document.documentElement.style.setProperty('--brand-hover',mixHex(color,'#000000',.12));
  document.documentElement.style.setProperty('--brand-soft',mixHex(color,'#ffffff',.90));
  applySchoolFavicon(color);
  document.getElementById('themeColorMeta')?.setAttribute('content',color);
}


function showState(name){
  document.body.dataset.authState=name;
  document.querySelector('.auth-card')?.classList.toggle('connect-open',name==='connect');
  Object.values(states).forEach(el=>el?.classList.add('hidden'));
  states[name]?.classList.remove('hidden');
}
function showError(el,message){el.textContent=message;el.classList.remove('hidden')}
function clearError(el){el?.classList.add('hidden');if(el)el.textContent=''}

async function api(url,options={}){
  const response=await fetch(url,{
    credentials:'same-origin',
    headers:{'Content-Type':'application/json',...(options.headers||{})},
    ...options
  });
  let data;
  try{data=await response.json()}catch{throw new Error('Сервер вернул некорректный ответ.')}
  if(!response.ok||data.ok===false)throw new Error(data.error||'Не удалось выполнить запрос.');
  return data;
}

async function initialize(){
  const hashParams=new URLSearchParams(String(window.location.hash||'').replace(/^#/,''));
  const queryParams=new URLSearchParams(window.location.search);
  const resetToken=hashParams.get('reset')||queryParams.get('reset')||'';
  if(/^[a-f0-9]{64}$/i.test(resetToken)){
    passwordResetToken=resetToken;
    window.history.replaceState(null,'','./login.html');
    showState('resetPassword');
    return;
  }

  showState('loading');
  try{
    const me=await api('./api/auth/me.php');
    if(me.authenticated){window.location.replace('./index.html');return}
    const setup=await api('./api/setup/status.php');
    showState(setup.needs_setup?'setup':queryParams.get('connect')==='1'?'connect':'login');
  }catch(error){
    document.getElementById('serverErrorText').textContent=error.message+' Проверьте поддержку PHP и SQLite на хостинге.';
    showState('error');
  }
}

document.getElementById('forgotPasswordBtn')?.addEventListener('click',()=>{
  const loginIdentity=document.querySelector('#loginForm [name="identity"]')?.value||'';
  const recoveryIdentity=document.getElementById('recoveryIdentity');
  if(recoveryIdentity) recoveryIdentity.value=loginIdentity;
  clearError(document.getElementById('forgotPasswordError'));
  document.getElementById('forgotPasswordResult')?.classList.add('hidden');
  showState('forgotPassword');
  setTimeout(()=>recoveryIdentity?.focus(),50);
});

document.getElementById('backToLoginFromRecovery')?.addEventListener('click',()=>showState('login'));
document.getElementById('backToLoginFromReset')?.addEventListener('click',()=>{
  passwordResetToken='';
  window.history.replaceState(null,'','./login.html');
  showState('login');
});

document.getElementById('forgotStudentPinBtn')?.addEventListener('click',()=>{
  document.getElementById('studentRecoveryNote')?.classList.toggle('hidden');
});

document.getElementById('forgotPasswordForm')?.addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget;
  const error=document.getElementById('forgotPasswordError');
  const result=document.getElementById('forgotPasswordResult');
  const button=form.querySelector('button[type="submit"]');
  clearError(error);
  result?.classList.add('hidden');
  button.disabled=true;
  button.textContent='Отправляем...';

  try{
    const identity=String(new FormData(form).get('identity')||'').trim();
    const data=await api('./api/auth/request-password-reset.php',{
      method:'POST',
      body:JSON.stringify({identity})
    });
    if(result){
      result.textContent=data.message||'Если учётная запись найдена, письмо отправлено.';
      result.classList.remove('hidden');
    }
  }catch(e){
    showError(error,e.message);
  }finally{
    button.disabled=false;
    button.textContent='Отправить ссылку';
  }
});

document.getElementById('resetPasswordForm')?.addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget;
  const error=document.getElementById('resetPasswordError');
  const result=document.getElementById('resetPasswordResult');
  const button=form.querySelector('button[type="submit"]');
  clearError(error);
  result?.classList.add('hidden');

  const token=passwordResetToken;
  const values=Object.fromEntries(new FormData(form).entries());

  button.disabled=true;
  button.textContent='Сохраняем...';

  try{
    const data=await api('./api/auth/reset-password.php',{
      method:'POST',
      body:JSON.stringify({
        token,
        new_password:values.new_password||'',
        confirm_password:values.confirm_password||''
      })
    });
    form.querySelectorAll('input').forEach(input=>input.disabled=true);
    button.classList.add('hidden');
    if(result){
      result.innerHTML=escapeHtml(data.message||'Пароль изменён.')+'<br><b>Теперь войдите с новым паролем.</b>';
      result.classList.remove('hidden');
    }
    passwordResetToken='';
    window.history.replaceState(null,'','./login.html');
    const back=document.getElementById('backToLoginFromReset');
    if(back) back.textContent='Перейти ко входу';
  }catch(e){
    showError(error,e.message);
  }finally{
    if(!button.classList.contains('hidden')){
      button.disabled=false;
      button.textContent='Сохранить новый пароль';
    }
  }
});

document.getElementById('studentModeBtn')?.addEventListener('click',()=>showState('studentCode'));
document.getElementById('staffModeBtn')?.addEventListener('click',()=>showState('login'));
document.getElementById('backToStaffLogin')?.addEventListener('click',()=>showState('login'));
document.getElementById('backToCode')?.addEventListener('click',()=>showState('studentCode'));
document.getElementById('backToStudentList')?.addEventListener('click',()=>showState('studentSelect'));

document.getElementById('studentCodeForm')?.addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget;
  const error=document.getElementById('studentCodeError');
  const button=form.querySelector('button[type="submit"]');
  clearError(error);button.disabled=true;button.textContent='Ищем класс...';

  try{
    const code=String(new FormData(form).get('code')||'').trim().toUpperCase().replace(/\s+/g,'');
    const data=await api('./api/student/class.php',{method:'POST',body:JSON.stringify({code})});
    studentSession={code,className:data.class.name,students:data.students||[],selected:null};
    applyBranding(data.branding);
    document.getElementById('studentClassTitle').textContent=data.class.name+' — выберите себя';
    document.getElementById('studentNameSearch').value='';
    renderStudents();
    showState('studentSelect');
  }catch(e){
    showError(error,e.message);
  }finally{
    button.disabled=false;button.textContent='Продолжить';
  }
});

function renderStudents(){
  const list=document.getElementById('studentList');
  const query=(document.getElementById('studentNameSearch')?.value||'').trim().toLowerCase();
  const students=studentSession.students.filter(student=>
    (student.last_name+' '+student.first_name).toLowerCase().includes(query)
  );

  if(!students.length){
    list.innerHTML='<div class="empty-picker">Ученик не найден.</div>';
    return;
  }

  list.innerHTML=students.map(student=>`
    <button class="student-option" type="button" data-student-id="${student.id}">
      <span class="student-option-avatar">${escapeHtml((student.first_name||'?').charAt(0))}</span>
      <span><b>${escapeHtml(student.last_name)} ${escapeHtml(student.first_name)}</b><small>${Number(student.activated)?'PIN уже создан':'Первый вход'}</small></span>
      <span class="student-option-arrow">›</span>
    </button>
  `).join('');

  list.querySelectorAll('[data-student-id]').forEach(button=>button.addEventListener('click',()=>{
    const id=Number(button.dataset.studentId);
    const student=studentSession.students.find(item=>Number(item.id)===id);
    if(!student)return;
    studentSession.selected=student;
    document.getElementById('selectedStudentName').textContent=student.last_name+' '+student.first_name;
    document.getElementById('studentPinHint').textContent=Number(student.activated)
      ? 'Введите PIN, который вы создали при первом входе.'
      : 'Первый вход: придумайте PIN из 4–6 цифр. Он понадобится при следующих входах.';
    document.getElementById('studentPin').value='';
    clearError(document.getElementById('studentPinError'));
    document.getElementById('studentRecoveryNote')?.classList.add('hidden');
    showState('studentPin');
    setTimeout(()=>document.getElementById('studentPin')?.focus(),50);
  }));
}

function escapeHtml(value){
  return String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[char]);
}

document.getElementById('studentNameSearch')?.addEventListener('input',renderStudents);

document.getElementById('studentPinForm')?.addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget;
  const error=document.getElementById('studentPinError');
  const button=form.querySelector('button[type="submit"]');
  clearError(error);

  if(!studentSession.selected){showState('studentSelect');return}

  button.disabled=true;button.textContent='Входим...';
  try{
    const pin=String(new FormData(form).get('pin')||'').trim();
    await api('./api/student/login.php',{
      method:'POST',
      body:JSON.stringify({
        code:studentSession.code,
        student_id:studentSession.selected.id,
        pin
      })
    });
    window.location.replace('./index.html');
  }catch(e){
    showError(error,e.message);
  }finally{
    button.disabled=false;button.textContent='Войти';
  }
});

document.getElementById('setupForm').addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget,error=document.getElementById('setupError'),button=form.querySelector('button[type="submit"]');
  error.classList.add('hidden');button.disabled=true;button.textContent='Создаём...';
  try{
    await api('./api/setup/create-admin.php',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form).entries()))});
    window.location.replace('./index.html');
  }catch(e){showError(error,e.message);button.disabled=false;button.textContent='Создать администратора'}
});

document.getElementById('loginForm').addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget,error=document.getElementById('loginError'),button=form.querySelector('button[type="submit"]');
  error.classList.add('hidden');button.disabled=true;button.textContent='Входим...';
  try{
    await api('./api/auth/login.php',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form).entries()))});
    window.location.replace('./index.html');
  }catch(e){showError(error,e.message);button.disabled=false;button.textContent='Войти'}
});

document.querySelectorAll('[data-password-target]').forEach(button=>button.addEventListener('click',()=>{
  const input=document.getElementById(button.dataset.passwordTarget),visible=input.type==='text';
  input.type=visible?'password':'text';button.textContent=visible?'Показать':'Скрыть';
}));

const connectForm=document.getElementById('connectForm');
function syncConnectKind(){connectForm.elements.school_name.required=connectForm.elements.kind.value==='school';}
connectForm?.querySelectorAll('[name="kind"]').forEach(r=>r.addEventListener('change',syncConnectKind));if(connectForm)syncConnectKind();
function openConnect(){connectForm.classList.remove('hidden');document.getElementById('connectSuccess').classList.add('hidden');clearError(document.getElementById('connectError'));showState('connect');connectForm.querySelector('[name="kind"]:checked')?.focus();}
document.getElementById('openConnectBtn')?.addEventListener('click',openConnect);
document.getElementById('backFromConnect')?.addEventListener('click',()=>showState('login'));
document.getElementById('connectDone')?.addEventListener('click',()=>showState('login'));
connectForm?.addEventListener('submit',async event=>{
  event.preventDefault();
  const button=connectForm.querySelector('button[type="submit"]'),error=document.getElementById('connectError');
  clearError(error);button.disabled=true;button.textContent='Отправляем…';
  try{
    const payload=Object.fromEntries(new FormData(connectForm));payload.consent=connectForm.elements.consent.checked;
    await api('./api/connection/submit.php',{method:'POST',body:JSON.stringify(payload)});
    connectForm.reset();syncConnectKind();connectForm.classList.add('hidden');document.getElementById('connectSuccess').classList.remove('hidden');document.getElementById('connectDone').focus();
  }catch(e){showError(error,e.message);}
  finally{button.disabled=false;button.textContent='Отправить заявку';}
});
document.getElementById('retryBtn').addEventListener('click',initialize);
initialize();
