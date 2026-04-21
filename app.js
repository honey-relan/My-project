/* ================================================
   Mahadev Clinic — app.js  v4.0
   Rating System | Sunday Off | SMS Reminders
   Dark Mode | Cancel/Reschedule | Export CSV
================================================ */
const DOCTOR_PHONE='9999999999',DOCTOR_PASS='doctor123',DOCTOR_NAME='Dr. Sandeep (Physiotherapist)';
const SLOTS=['06:00 PM','06:30 PM','07:00 PM','07:30 PM','08:00 PM','08:30 PM','09:00 PM','09:30 PM'];
const LS_APPT=p=>`mahadev_appt_${p}`,LS_ADR=p=>`mahadev_adr_${p}`,LS_VISIT=p=>`mahadev_visit_${p}`,LS_RATINGS='mahadev_ratings';
const STAR_LABELS=['','Poor','Fair','Good','Very Good','Excellent'];

let currentPhone=null,currentRole='patient',appointments=[],adrRecords=[],ratings=[];
let currentPage='home',selectedSlot=null,countersRan=false,selectedLoginRole='patient';
let pendingRatingApptId=null,reschedSelectedSlot=null;

const loginPage=document.getElementById('loginPage'),app=document.getElementById('app');
const loaderWrap=document.getElementById('loaderWrap'),toastEl=document.getElementById('toast');
const sidebar=document.getElementById('sidebar'),mobOverlay=document.getElementById('mobOverlay');

// ── STORAGE ──────────────────────────────────
function loadUserData(p){
  try{appointments=JSON.parse(localStorage.getItem(LS_APPT(p)))||[];}catch{appointments=[];}
  try{adrRecords=JSON.parse(localStorage.getItem(LS_ADR(p)))||[];}catch{adrRecords=[];}
  try{ratings=JSON.parse(localStorage.getItem(LS_RATINGS))||[];}catch{ratings=[];}
}
function saveAppointments(){localStorage.setItem(LS_APPT(currentPhone),JSON.stringify(appointments));}
function saveAdr(){localStorage.setItem(LS_ADR(currentPhone),JSON.stringify(adrRecords));}
function saveRatings(){localStorage.setItem(LS_RATINGS,JSON.stringify(ratings));}
function getAllAppointments(){const a=[];for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{(JSON.parse(localStorage.getItem(k))||[]).forEach(x=>a.push(x));}catch{}}return a;}
function getAllAdr(){const a=[];for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_adr_'))try{(JSON.parse(localStorage.getItem(k))||[]).forEach(x=>a.push(x));}catch{}}return a;}
function getAllRatings(){try{return JSON.parse(localStorage.getItem(LS_RATINGS))||[];}catch{return[];}}
function getVisitCount(p){return parseInt(localStorage.getItem(LS_VISIT(p))||'0');}
function incrementVisit(p){const v=getVisitCount(p)+1;localStorage.setItem(LS_VISIT(p),v);return v;}

// ── DARK MODE ─────────────────────────────────
const darkKey='mahadev_dark';
function initDark(){const d=localStorage.getItem(darkKey)==='1';document.documentElement.setAttribute('data-theme',d?'dark':'light');updateDarkIcons(d);}
function toggleDark(){const d=document.documentElement.getAttribute('data-theme')==='dark';document.documentElement.setAttribute('data-theme',d?'light':'dark');localStorage.setItem(darkKey,d?'0':'1');updateDarkIcons(!d);}
function updateDarkIcons(isDark){const ic=isDark?'fa-sun':'fa-moon';document.getElementById('darkIcon').className=`fa-solid ${ic}`;document.getElementById('darkIconMob').className=`fa-solid ${ic}`;}
document.getElementById('darkToggle').addEventListener('click',toggleDark);
document.getElementById('darkToggleMob').addEventListener('click',toggleDark);
initDark();

// ── LOADER / TOAST ────────────────────────────
function showLoader(cb,ms=360){loaderWrap.classList.add('show');setTimeout(()=>{loaderWrap.classList.remove('show');cb&&cb();},ms);}
let toastTimer;
function toast(msg,type='info'){clearTimeout(toastTimer);const icons={success:'✅',error:'❌',info:'ℹ️',warn:'⚠️'};toastEl.className=`toast ${type}`;toastEl.innerHTML=`<span>${icons[type]||'ℹ️'}</span><span>${msg}</span>`;toastEl.classList.add('show');toastTimer=setTimeout(()=>toastEl.classList.remove('show'),3800);}

// ── ROLE TOGGLE ───────────────────────────────
function setRole(r){selectedLoginRole=r;document.getElementById('rolePatientBtn').classList.toggle('active',r==='patient');document.getElementById('roleDoctorBtn').classList.toggle('active',r==='doctor');document.querySelector('.lc-sub').textContent=r==='doctor'?'Sign in as Doctor':'Sign in as Patient';}

// ── LOGIN ─────────────────────────────────────
document.getElementById('loginForm').addEventListener('submit',e=>{
  e.preventDefault();
  const phone=document.getElementById('lPhone').value.trim(),pass=document.getElementById('lPass').value;
  let ok=true;
  document.getElementById('lPhoneErr').textContent='';document.getElementById('lPassErr').textContent='';
  if(!/^\d{10}$/.test(phone)){document.getElementById('lPhoneErr').textContent='Enter a valid 10-digit phone number.';ok=false;}
  if(pass.length<6){document.getElementById('lPassErr').textContent='Password must be at least 6 characters.';ok=false;}
  if(!ok)return;
  if(selectedLoginRole==='doctor'&&(phone!==DOCTOR_PHONE||pass!==DOCTOR_PASS)){document.getElementById('lPassErr').textContent='Invalid doctor credentials.';return;}
  showLoader(()=>{
    currentPhone=phone;currentRole=selectedLoginRole;
    if(currentRole==='patient'){
      loadUserData(phone);const visits=incrementVisit(phone);
      setupPatientUI();navigate('home');
      if(visits>1&&appointments.length>0)setTimeout(()=>toast(`Welcome back! You have ${appointments.length} appointment(s) on file.`,'info'),500);
      else setTimeout(()=>toast('Welcome to Mahadev Clinic!','success'),300);
      scheduleAllReminders();
    }else{
      try{ratings=JSON.parse(localStorage.getItem(LS_RATINGS))||[];}catch{ratings=[];}
      setupDoctorUI();navigate('doc-dashboard');
      setTimeout(()=>toast('Welcome, Dr. Sandeep!','success'),300);
    }
    loginPage.classList.add('hidden');app.classList.remove('hidden');
    document.getElementById('sbPhone').textContent='+91 '+phone;
    document.getElementById('tbPhone').textContent='+91 '+phone;
  });
});
function setupPatientUI(){document.getElementById('patientNav').classList.remove('hidden');document.getElementById('doctorNav').classList.add('hidden');document.getElementById('sbRoleLabel').textContent='Patient';document.getElementById('sbAvatarIcon').innerHTML='<i class="fa-solid fa-user"></i>';document.getElementById('sbAvatarIcon').className='sb-avatar';}
function setupDoctorUI(){document.getElementById('patientNav').classList.add('hidden');document.getElementById('doctorNav').classList.remove('hidden');document.getElementById('sbRoleLabel').textContent='Doctor';document.getElementById('sbAvatarIcon').innerHTML='<i class="fa-solid fa-user-doctor"></i>';document.getElementById('sbAvatarIcon').className='sb-avatar doc-avatar-sb';}
document.getElementById('eyeBtn').addEventListener('click',()=>{const i=document.getElementById('lPass'),c=document.getElementById('eyeIco');i.type=i.type==='password'?'text':'password';c.className=i.type==='text'?'fa-solid fa-eye-slash':'fa-solid fa-eye';});

// ── LOGOUT ────────────────────────────────────
document.getElementById('logoutBtn').addEventListener('click',e=>{e.preventDefault();showLoader(()=>{currentPhone=null;appointments=[];adrRecords=[];ratings=[];countersRan=false;currentPage='home';app.classList.add('hidden');loginPage.classList.remove('hidden');document.getElementById('lPhone').value='';document.getElementById('lPass').value='';document.getElementById('lPhoneErr').textContent='';document.getElementById('lPassErr').textContent='';setRole('patient');closeSidebar();});});

// ── NAVIGATION ────────────────────────────────
function navigate(page){
  showLoader(()=>{
    document.querySelectorAll('.page').forEach(p=>p.classList.remove('active'));
    document.querySelectorAll('.ni[data-page]').forEach(n=>n.classList.toggle('active',n.dataset.page===page));
    const t=document.getElementById('page-'+page);if(t)t.classList.add('active');
    currentPage=page;closeSidebar();
    if(page==='home')initHome();
    if(page==='features')initFeatures();
    if(page==='dashboard')renderDashboard();
    if(page==='appointment'){resetApptForm();loadRatingPreview();}
    if(page==='adr')renderAdr();
    if(page==='profile')renderProfile();
    if(page==='doc-dashboard')renderDocDashboard();
    if(page==='doc-appointments')renderDocAppointments();
    if(page==='doc-patients')renderDocPatients();
    if(page==='doc-adr')renderDocAdr();
    if(page==='doc-ratings')renderDocRatings();
  });
}
document.querySelectorAll('.ni[data-page]').forEach(item=>item.addEventListener('click',e=>{e.preventDefault();navigate(item.dataset.page);}));
document.getElementById('ham').addEventListener('click',()=>{sidebar.classList.toggle('open');mobOverlay.classList.toggle('show');});
mobOverlay.addEventListener('click',closeSidebar);
function closeSidebar(){sidebar.classList.remove('open');mobOverlay.classList.remove('show');}

// ── HOME ──────────────────────────────────────
function initHome(){
  if(!countersRan){countersRan=true;runCounters();}
  const today=new Date().toISOString().split('T')[0];
  let tc=0;for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{tc+=(JSON.parse(localStorage.getItem(k))||[]).filter(a=>a.date===today).length;}catch{}}
  document.getElementById('todayEl').textContent=tc;
  const allR=getAllRatings();
  if(allR.length>0){const avg=(allR.reduce((s,r)=>s+r.rating,0)/allR.length).toFixed(1);document.getElementById('ratingEl').textContent=avg+'★';document.getElementById('heroRatingVal').textContent=avg;}
}
function runCounters(){
  document.querySelectorAll('.cnt').forEach(el=>{const t=+el.dataset.t;let c=0;const s=t/(1800/16),ti=setInterval(()=>{c+=s;if(c>=t){c=t;clearInterval(ti);}el.textContent=t>=1000?Math.floor(c).toLocaleString()+'+':Math.floor(c)+(t===15?'+':'');},16);});
}
function initFeatures(){document.querySelectorAll('.ac').forEach((c,i)=>{c.classList.remove('vis');c.style.transitionDelay=(i*75)+'ms';setTimeout(()=>c.classList.add('vis'),40);});}

// ── SUNDAY CHECK ──────────────────────────────
function isSunday(dateStr){if(!dateStr)return false;const d=new Date(dateStr+'T00:00:00');return d.getDay()===0;}

// ── APPOINTMENT FORM ──────────────────────────
const fDateEl=document.getElementById('fDate');
fDateEl.min=new Date().toISOString().split('T')[0];
fDateEl.addEventListener('change',()=>{
  selectedSlot=null;document.getElementById('fSlot').value='';
  const sw=document.getElementById('sundayWarn');
  if(isSunday(fDateEl.value)){sw.classList.remove('hidden');document.getElementById('slotGrid').innerHTML='';document.getElementById('slotInfo').style.display='flex';return;}
  sw.classList.add('hidden');renderSlots(fDateEl.value);
});

function resetApptForm(){
  document.getElementById('apptForm').reset();selectedSlot=null;
  document.getElementById('fSlot').value='';document.getElementById('slotGrid').innerHTML='';
  document.getElementById('slotInfo').style.display='flex';document.getElementById('sundayWarn').classList.add('hidden');
  ['fNameErr','fAgeErr','fGenderErr','fDateErr','fSlotErr'].forEach(id=>document.getElementById(id).textContent='');
  if(appointments.length>0){const l=appointments[appointments.length-1];document.getElementById('fName').value=l.name;document.getElementById('fAge').value=l.age;document.getElementById('fGender').value=l.gender;}
  // restore notification toggles
  document.getElementById('notifySms').checked = true;
  document.getElementById('notifyWa').checked  = true;
  updateNotifyInfoRow();
}

// Update info row text based on toggle state
function updateNotifyInfoRow(){
  const sms=document.getElementById('notifySms').checked;
  const wa =document.getElementById('notifyWa').checked;
  const row=document.getElementById('notifyInfoRow');
  const ch =[sms&&'SMS',wa&&'WhatsApp'].filter(Boolean).join(' & ');
  if(ch){row.innerHTML=`<i class="fa-solid fa-circle-check" style="color:var(--green)"></i><span>${ch} reminder will be sent 30 minutes before your appointment</span>`;}
  else  {row.innerHTML=`<i class="fa-solid fa-bell-slash" style="color:var(--muted)"></i><span style="color:var(--muted)">No reminders selected.</span>`;}
}
document.getElementById('notifySms').addEventListener('change',updateNotifyInfoRow);
document.getElementById('notifyWa').addEventListener('change', updateNotifyInfoRow);

function renderSlots(date){
  const grid=document.getElementById('slotGrid'),info=document.getElementById('slotInfo');
  grid.innerHTML='';if(!date){info.style.display='flex';return;}info.style.display='none';
  let booked=[];
  for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{(JSON.parse(localStorage.getItem(k))||[]).filter(a=>a.date===date&&a.status!=='Cancelled').forEach(a=>booked.push(a.slot));}catch{}}
  SLOTS.forEach(slot=>{
    const isBooked=booked.includes(slot);
    const btn=document.createElement('button');btn.type='button';
    btn.className='slot-btn'+(isBooked?' booked':'');
    btn.innerHTML=`<span class="slot-time">${slot}</span><span class="slot-status">${isBooked?'✗ Booked':'✓ Available'}</span>`;
    btn.disabled=isBooked;
    if(!isBooked)btn.addEventListener('click',()=>{document.querySelectorAll('.slot-btn').forEach(b=>b.classList.remove('selected'));btn.classList.add('selected');selectedSlot=slot;document.getElementById('fSlot').value=slot;document.getElementById('fSlotErr').textContent='';});
    grid.appendChild(btn);
  });
}

document.getElementById('apptForm').addEventListener('submit',e=>{
  e.preventDefault();if(!validateAppt())return;
  const date=fDateEl.value,slot=selectedSlot;
  if(isSunday(date)){document.getElementById('fDateErr').textContent='Clinic is closed on Sunday.';return;}
  let ab=false;for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{if((JSON.parse(localStorage.getItem(k))||[]).some(a=>a.date===date&&a.slot===slot&&a.status!=='Cancelled')){ab=true;break;}}catch{}}
  if(ab){toast('This slot was just booked. Please choose another.','error');renderSlots(date);selectedSlot=null;document.getElementById('fSlot').value='';return;}
  const appt={id:Date.now(),phone:currentPhone,name:document.getElementById('fName').value.trim(),age:document.getElementById('fAge').value,gender:document.getElementById('fGender').value,date,slot,notes:document.getElementById('fNotes').value.trim(),doctor:DOCTOR_NAME,status:'Pending',rated:false,
    notifySms: document.getElementById('notifySms').checked,
    notifyWa:  document.getElementById('notifyWa').checked,
  };
  appointments.push(appt);saveAppointments();
  scheduleReminder(appt);
  // Send immediate booking confirmation SMS+WhatsApp via PHP/Twilio
  sendBookingConfirmationSms(appt);
  const channels = [appt.notifySms && 'SMS', appt.notifyWa && 'WhatsApp'].filter(Boolean).join(' & ') || 'none';
  toast(`Appointment confirmed! Confirmation sent via ${channels}.`,'success');
  setTimeout(()=>navigate('dashboard'),1100);
});

function validateAppt(){
  let ok=true;['fNameErr','fAgeErr','fGenderErr','fDateErr','fSlotErr'].forEach(id=>document.getElementById(id).textContent='');
  [{id:'fName',err:'fNameErr',msg:'Patient name is required.',fn:v=>v.trim().length>=2},{id:'fAge',err:'fAgeErr',msg:'Enter a valid age (1-120).',fn:v=>v&&+v>=1&&+v<=120},{id:'fGender',err:'fGenderErr',msg:'Please select a gender.',fn:v=>v!==''},{id:'fDate',err:'fDateErr',msg:'Please select a date.',fn:v=>v!==''}].forEach(c=>{if(!c.fn(document.getElementById(c.id).value)){document.getElementById(c.err).textContent=c.msg;ok=false;}});
  if(!selectedSlot){document.getElementById('fSlotErr').textContent='Please select a time slot.';ok=false;}
  return ok;
}

// ── RATING PREVIEW (Booking page) ─────────────
function loadRatingPreview(){
  const allR=getAllRatings();
  const strip=document.getElementById('ratingPreviewStrip');
  if(allR.length===0){strip.style.display='none';return;}
  strip.style.display='flex';
  const avg=allR.reduce((s,r)=>s+r.rating,0)/allR.length;
  document.getElementById('rpsAvg').textContent=avg.toFixed(1);
  document.getElementById('rpsCount').textContent=allR.length;
  document.getElementById('rpsStars').innerHTML=renderStarsHTML(avg);
  const recent=allR.filter(r=>r.feedback).sort((a,b)=>b.id-a.id).slice(0,3);
  document.getElementById('rpsReviews').innerHTML=recent.map(r=>`<div class="rps-review-item"><span class="rps-review-stars">${'★'.repeat(r.rating)}${'☆'.repeat(5-r.rating)}</span><span class="rps-review-text">"${esc(r.feedback)}"</span></div>`).join('');
}

// ── PATIENT DASHBOARD ─────────────────────────
function renderDashboard(){
  const today=new Date().toISOString().split('T')[0];
  const upcoming=appointments.filter(a=>a.date>=today&&a.status==='Pending');
  const past=appointments.filter(a=>a.date<today||a.status==='Completed'||a.status==='Cancelled');
  document.getElementById('dTotal').textContent=appointments.length;
  document.getElementById('dUpcoming').textContent=upcoming.length;
  document.getElementById('dCompleted').textContent=appointments.filter(a=>a.status==='Completed').length;
  document.getElementById('dAdr').textContent=adrRecords.length;
  const visits=getVisitCount(currentPhone);
  const wEl=document.getElementById('dashWelcome');
  if(visits>1&&appointments.length>0)wEl.innerHTML=`<span class="welcome-back-tag"><i class="fa-solid fa-clock-rotate-left"></i> Welcome back! Your medical history is listed below.</span>`;
  else wEl.textContent='Your medical history and drug reactions are listed below';
  document.getElementById('upcomingPill').textContent=upcoming.length;
  document.getElementById('pastPill').textContent=past.length;
  renderApptTable('upcomingBody',upcoming,true);
  renderApptTable('pastBody',past,false);
}

function renderApptTable(tbodyId,list,isUpcoming){
  const tbody=document.getElementById(tbodyId);
  if(list.length===0){tbody.innerHTML=`<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-calendar-xmark"></i><p>${isUpcoming?'No upcoming appointments. <a href="#" onclick="navigate(\'appointment\')">Book one now</a>':'No past appointments yet.'}</p></div></td></tr>`;return;}
  const sorted=[...list].sort((a,b)=>isUpcoming?a.date.localeCompare(b.date):b.date.localeCompare(a.date));
  tbody.innerHTML=sorted.map((a,i)=>{
    const myRating=ratings.find(r=>r.apptId===a.id);
    const ratingCell=isUpcoming?'':`<td>${myRating?renderStarsHTML(myRating.rating,true):`${a.status==='Completed'?`<button class="action-btn rate-btn" onclick="openRatingModal(${a.id})"><i class="fa-solid fa-star"></i> Rate</button>`:'—'}`}</td>`;
    return `<tr class="${isUpcoming?'row-upcoming':'row-past'}">
      <td>${i+1}</td><td><strong>${esc(a.name)}</strong></td><td>${esc(a.age)}</td><td>${esc(a.gender)}</td>
      <td>${fmtDate(a.date)}</td><td>${esc(a.slot)}</td>
      <td class="notes-cell">${a.notes?esc(a.notes):'<span class="no-notes">—</span>'}</td>
      <td><span class="badge ${a.status.toLowerCase()}">${a.status==='Pending'?'🕐':a.status==='Completed'?'✅':'❌'} ${a.status}</span></td>
      ${ratingCell}
      <td class="action-cell">
        ${a.status==='Pending'?`<button class="action-btn done-btn" onclick="markComplete(${a.id})"><i class="fa-solid fa-check"></i> Done</button><button class="action-btn reschedule-btn" onclick="openReschedModal(${a.id})"><i class="fa-solid fa-calendar-pen"></i></button><button class="action-btn cancel-btn" onclick="cancelAppt(${a.id})"><i class="fa-solid fa-xmark"></i></button>`:''}
        <button class="action-btn repeat-btn" onclick="repeatAppt(${a.id})" title="Repeat"><i class="fa-solid fa-rotate-right"></i></button>
      </td>
    </tr>`;
  }).join('');
}

function markComplete(id){
  const a=appointments.find(x=>x.id===id);
  if(a){a.status='Completed';saveAppointments();renderDashboard();toast('Marked as completed!','success');
    setTimeout(()=>openRatingModal(id),800);}
}
function cancelAppt(id){
  if(!confirm('Cancel this appointment?'))return;
  const a=appointments.find(x=>x.id===id);
  if(a){a.status='Cancelled';saveAppointments();renderDashboard();toast('Appointment cancelled.','info');}
}
function repeatAppt(id){
  const a=appointments.find(x=>x.id===id);if(!a)return;
  navigate('appointment');
  setTimeout(()=>{document.getElementById('fName').value=a.name;document.getElementById('fAge').value=a.age;document.getElementById('fGender').value=a.gender;document.getElementById('fNotes').value=a.notes||'';toast('Previous details pre-filled. Select a new date and slot.','info');},500);
}

// ── RESCHEDULE ────────────────────────────────
function openReschedModal(id){
  document.getElementById('reschedApptId').value=id;
  document.getElementById('reschedDate').value='';
  document.getElementById('reschedDate').min=new Date().toISOString().split('T')[0];
  document.getElementById('reschedSlotGrid').innerHTML='';
  document.getElementById('reschedSlotErr').textContent='';
  document.getElementById('reschedSundayWarn').classList.add('hidden');
  reschedSelectedSlot=null;
  document.getElementById('reschedModalBackdrop').classList.remove('hidden');
}
function closeReschedModal(){document.getElementById('reschedModalBackdrop').classList.add('hidden');}
document.getElementById('reschedClose').addEventListener('click',closeReschedModal);
document.getElementById('reschedDate').addEventListener('change',()=>{
  const d=document.getElementById('reschedDate').value;
  const sw=document.getElementById('reschedSundayWarn');
  reschedSelectedSlot=null;
  if(isSunday(d)){sw.classList.remove('hidden');document.getElementById('reschedSlotGrid').innerHTML='';return;}
  sw.classList.add('hidden');
  const grid=document.getElementById('reschedSlotGrid');grid.innerHTML='';
  let booked=[];for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{(JSON.parse(localStorage.getItem(k))||[]).filter(a=>a.date===d&&a.status!=='Cancelled').forEach(a=>booked.push(a.slot));}catch{}}
  SLOTS.forEach(slot=>{const isB=booked.includes(slot);const btn=document.createElement('button');btn.type='button';btn.className='slot-btn'+(isB?' booked':'');btn.innerHTML=`<span class="slot-time">${slot}</span><span class="slot-status">${isB?'✗ Booked':'✓ Available'}</span>`;btn.disabled=isB;if(!isB)btn.addEventListener('click',()=>{grid.querySelectorAll('.slot-btn').forEach(b=>b.classList.remove('selected'));btn.classList.add('selected');reschedSelectedSlot=slot;document.getElementById('reschedSlotErr').textContent='';});grid.appendChild(btn);});
});
function confirmReschedule(){
  const id=parseInt(document.getElementById('reschedApptId').value);
  const date=document.getElementById('reschedDate').value;
  if(!date){toast('Please select a date.','error');return;}
  if(isSunday(date)){toast('Clinic is closed on Sunday.','error');return;}
  if(!reschedSelectedSlot){document.getElementById('reschedSlotErr').textContent='Please select a time slot.';return;}
  let ab=false;for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.startsWith('mahadev_appt_'))try{if((JSON.parse(localStorage.getItem(k))||[]).some(a=>a.date===date&&a.slot===reschedSelectedSlot&&a.status!=='Cancelled'&&a.id!==id)){ab=true;break;}}catch{}}
  if(ab){toast('That slot is already booked.','error');return;}
  const a=appointments.find(x=>x.id===id);
  if(a){a.date=date;a.slot=reschedSelectedSlot;saveAppointments();closeReschedModal();renderDashboard();scheduleReminder(a);toast('Appointment rescheduled! New reminder set.','success');}
}

// ── RATING SYSTEM ─────────────────────────────
let selectedRating=0;
function openRatingModal(apptId){
  pendingRatingApptId=apptId;selectedRating=0;
  document.getElementById('ratingFeedback').value='';
  document.getElementById('starLabel').textContent='Tap a star to rate';
  document.querySelectorAll('.sp-star').forEach(s=>s.className='fa-regular fa-star sp-star');
  document.getElementById('ratingModalBackdrop').classList.remove('hidden');
}
function closeRatingModal(){document.getElementById('ratingModalBackdrop').classList.add('hidden');pendingRatingApptId=null;}
document.getElementById('ratingModalClose').addEventListener('click',closeRatingModal);
document.getElementById('ratingModalBackdrop').addEventListener('click',e=>{if(e.target===document.getElementById('ratingModalBackdrop'))closeRatingModal();});

document.querySelectorAll('.sp-star').forEach(star=>{
  star.addEventListener('mouseover',()=>highlightStars(+star.dataset.v));
  star.addEventListener('mouseout',()=>highlightStars(selectedRating));
  star.addEventListener('click',()=>{selectedRating=+star.dataset.v;highlightStars(selectedRating);document.getElementById('starLabel').textContent=STAR_LABELS[selectedRating];});
});
function highlightStars(n){document.querySelectorAll('.sp-star').forEach(s=>{const v=+s.dataset.v;s.className=v<=n?'fa-solid fa-star sp-star active':'fa-regular fa-star sp-star';});}

function submitRating(){
  if(selectedRating===0){toast('Please select a star rating.','error');return;}
  const existing=ratings.find(r=>r.apptId===pendingRatingApptId);
  if(existing){toast('You already rated this appointment.','info');closeRatingModal();return;}
  const record={id:Date.now(),phone:currentPhone,apptId:pendingRatingApptId,rating:selectedRating,feedback:document.getElementById('ratingFeedback').value.trim(),date:new Date().toISOString().split('T')[0]};
  ratings.push(record);saveRatings();
  closeRatingModal();renderDashboard();
  toast(`Thank you! You rated ${selectedRating} star${selectedRating>1?'s':''}.`,'success');
}

function renderStarsHTML(avg,small=false){
  const full=Math.floor(avg),half=avg-full>=0.5?1:0,empty=5-full-half;
  const sz=small?'font-size:.75rem':'font-size:.9rem';
  return `<span style="color:#f59e0b;${sz}">${'<i class="fa-solid fa-star"></i>'.repeat(full)}${half?'<i class="fa-solid fa-star-half-stroke"></i>':''}${'<i class="fa-regular fa-star"></i>'.repeat(empty)}</span>`;
}

// ── SMS REMINDER SYSTEM ───────────────────────
// PHP backend endpoint — set to '' to use JS-only fallback
const SMS_API = 'api_appointments.php';

const smsTimers = {};

/**
 * Schedule a client-side countdown that fires 30 min before the appointment.
 * When it fires it calls the PHP backend (Twilio) and falls back to UI alert.
 */
function scheduleReminder(appt) {
  if (smsTimers[appt.id]) clearTimeout(smsTimers[appt.id]);

  const apptTime    = parseSlotDateTime(appt.date, appt.slot);
  const reminderAt  = new Date(apptTime.getTime() - 30 * 60 * 1000);
  const delay       = reminderAt - Date.now();

  if (delay <= 0) return; // already past reminder window

  smsTimers[appt.id] = setTimeout(() => fireSmsReminder(appt), delay);
  console.log(`[SMS] Reminder scheduled for appt #${appt.id} in ${Math.round(delay/60000)} min`);
}

function scheduleAllReminders() {
  const today = new Date().toISOString().split('T')[0];
  appointments
    .filter(a => a.date >= today && a.status === 'Pending')
    .forEach(a => scheduleReminder(a));
}

/**
 * Fires when the 30-min countdown expires.
 * Tries PHP/Twilio first; falls back to UI notification if unavailable.
 */
async function fireSmsReminder(appt) {
  const patMsg = `Reminder: Your appointment at Mahadev Clinic is at ${appt.slot} today (${fmtDate(appt.date)}). Please arrive 5 minutes early.`;
  const docMsg = `Reminder: Appointment with ${appt.name} at ${appt.slot} today (${fmtDate(appt.date)}). — Mahadev Clinic`;

  // Always show in-app notification immediately
  showSmsPopup(patMsg);
  toast('📱 Sending SMS reminder…', 'info');

  if (SMS_API) {
    // ── Send patient SMS via PHP/Twilio ──────
    const patResult = await callSmsApi(appt.phone, patMsg, appt.id);
    // ── Send doctor SMS via PHP/Twilio ───────
    const docResult = await callSmsApi(DOCTOR_PHONE, docMsg, appt.id);

    if (patResult.success || docResult.success) {
      toast('✅ SMS Reminder sent successfully!', 'success');
      showSmsPopup(patMsg, true);
    } else {
      // Twilio failed — show fallback UI alert
      const errMsg = patResult.error || docResult.error || 'SMS delivery failed';
      console.warn('[SMS] Twilio error:', errMsg);
      toast('⚠️ SMS failed — showing in-app reminder instead.', 'warn');
      showSmsPopup(patMsg, false, errMsg);
    }
  } else {
    // No PHP backend configured — JS-only mode
    console.log('[SMS → Patient +91' + appt.phone + ']:', patMsg);
    console.log('[SMS → Doctor  +91' + DOCTOR_PHONE + ']:', docMsg);
    toast('📱 SMS Reminder triggered (demo mode).', 'info');
  }
}

/**
 * POST to api_appointments.php to send a real Twilio SMS.
 * Returns { success, sid, error }
 */
async function callSmsApi(phone, message, apptId = null) {
  try {
    const res = await fetch(SMS_API, {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        action:  'send_sms_direct',
        to:      phone,
        message: message,
        appt_id: apptId,
      }),
    });

    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    return data;
  } catch (err) {
    console.error('[SMS] API call failed:', err.message);
    return { success: false, error: err.message };
  }
}

/**
 * Send confirmation SMS immediately after booking via PHP backend.
 * Called right after saving the appointment.
 */
async function sendBookingConfirmationSms(appt) {
  if (!SMS_API) return;

  const patMsg = `Confirmed: Your appointment at Mahadev Clinic with Dr. Sandeep is on ${fmtDate(appt.date)} at ${appt.slot}. You will receive a reminder 30 min before.`;
  const docMsg = `New booking: ${appt.name} on ${fmtDate(appt.date)} at ${appt.slot}. — Mahadev Clinic`;

  const [patRes, docRes] = await Promise.all([
    callSmsApi(appt.phone, patMsg, appt.id),
    callSmsApi(DOCTOR_PHONE, docMsg, appt.id),
  ]);

  if (patRes.success) {
    console.log('[SMS] Confirmation sent to patient. SID:', patRes.sid);
  } else {
    console.warn('[SMS] Patient confirmation failed:', patRes.error);
  }
  if (docRes.success) {
    console.log('[SMS] Confirmation sent to doctor. SID:', docRes.sid);
  }
}
/**
 * Parse "06:30 PM" + "2025-04-20" into a JS Date object.
 */
function parseSlotDateTime(dateStr, slot) {
  const [timePart, meridiem] = slot.split(' ');
  let [h, m] = timePart.split(':').map(Number);
  if (meridiem === 'PM' && h !== 12) h += 12;
  if (meridiem === 'AM' && h === 12) h = 0;
  return new Date(`${dateStr}T${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}:00`);
}

/**
 * Show the in-app SMS notification popup.
 * @param {string}  msg      Message text
 * @param {boolean} success  true = green tick, false = warning
 * @param {string}  errNote  Optional error note shown in subtitle
 */
function showSmsPopup(msg, success = true, errNote = '') {
  const popup   = document.getElementById('smsPopup');
  const msgEl   = document.getElementById('smsPopupMsg');
  const iconEl  = popup.querySelector('.sms-popup-icon i');
  const titleEl = popup.querySelector('.sms-popup-title');

  if (success === false && errNote) {
    titleEl.textContent = 'SMS Failed — In-App Reminder';
    iconEl.className    = 'fa-solid fa-triangle-exclamation';
    popup.style.borderLeftColor = 'var(--orange)';
  } else if (success) {
    titleEl.textContent = 'SMS Reminder Sent ✓';
    iconEl.className    = 'fa-solid fa-circle-check';
    popup.style.borderLeftColor = 'var(--teal-l)';
  } else {
    titleEl.textContent = 'SMS Reminder';
    iconEl.className    = 'fa-solid fa-message';
    popup.style.borderLeftColor = 'var(--teal-l)';
  }

  msgEl.textContent = msg;
  popup.classList.remove('hidden');
  setTimeout(() => popup.classList.add('hidden'), 7000);
}

// ── PATIENT ADR ───────────────────────────────
function renderAdr(){
  const mild=adrRecords.filter(r=>r.type==='Mild').length,mod=adrRecords.filter(r=>r.type==='Moderate').length,sev=adrRecords.filter(r=>r.type==='Severe').length;
  document.getElementById('adrMildCount').textContent=mild;document.getElementById('adrModCount').textContent=mod;document.getElementById('adrSevCount').textContent=sev;
  const al=document.getElementById('severeAlert');if(sev>0){al.classList.remove('hidden');document.getElementById('severeAlertText').textContent=` You have ${sev} severe ADR record(s). Please consult Dr. Sandeep immediately.`;}else al.classList.add('hidden');
  const grid=document.getElementById('adrGrid'),empty=document.getElementById('adrEmpty');
  grid.querySelectorAll('.adr-card').forEach(c=>c.remove());
  if(adrRecords.length===0){empty.style.display='flex';return;}empty.style.display='none';
  [...adrRecords].sort((a,b)=>{const o={Severe:0,Moderate:1,Mild:2};return o[a.type]!==o[b.type]?o[a.type]-o[b.type]:b.date.localeCompare(a.date);}).forEach(r=>grid.appendChild(buildAdrCard(r,false)));
}
function buildAdrCard(r,isDoc=false){
  const div=document.createElement('div');div.className=`adr-card adr-${r.type.toLowerCase()}${r.type==='Severe'?' adr-severe-glow':''}`;
  const bm={Mild:'<span class="adr-badge mild-b">🟢 Mild</span>',Moderate:'<span class="adr-badge mod-b">🟡 Moderate</span>',Severe:'<span class="adr-badge sev-b">🔴 Severe</span>'};
  div.innerHTML=`<div class="adr-card-hdr"><div class="adr-med-name"><i class="fa-solid fa-capsules"></i> ${esc(r.medicine)}</div>${bm[r.type]||''}</div>
    <div class="adr-card-body">
      ${isDoc?`<div class="adr-field"><span class="adr-label"><i class="fa-solid fa-phone"></i> Patient</span><span>+91 ${esc(r.phone)}</span></div>`:''}
      <div class="adr-field"><span class="adr-label"><i class="fa-solid fa-calendar"></i> Date</span><span>${fmtDate(r.date)}</span></div>
      <div class="adr-field"><span class="adr-label"><i class="fa-solid fa-stethoscope"></i> Symptoms</span><span>${esc(r.symptoms)}</span></div>
      ${r.notes?`<div class="adr-field"><span class="adr-label"><i class="fa-solid fa-pen"></i> Notes</span><span>${esc(r.notes)}</span></div>`:''}
    </div>
    <div class="adr-card-footer">${!isDoc?`<button class="adr-del-btn" onclick="deleteAdr(${r.id})"><i class="fa-solid fa-trash"></i> Delete</button>`:'<span></span>'}</div>`;
  return div;
}
function deleteAdr(id){if(!confirm('Delete this ADR record?'))return;adrRecords=adrRecords.filter(r=>r.id!==id);saveAdr();renderAdr();document.getElementById('dAdr').textContent=adrRecords.length;toast('ADR record deleted.','info');}

// ── ADR MODAL ─────────────────────────────────
function openAdrModal(){
  const sel=document.getElementById('adrAppt');sel.innerHTML='<option value="">— Not linked —</option>';
  appointments.forEach(a=>{const o=document.createElement('option');o.value=a.id;o.textContent=`${fmtDate(a.date)} ${a.slot} — ${a.name}`;sel.appendChild(o);});
  document.getElementById('adrDate').max=new Date().toISOString().split('T')[0];
  document.getElementById('adrModalBackdrop').classList.remove('hidden');document.getElementById('adrForm').reset();
  ['adrMedErr','adrTypeErr','adrDateErr','adrSympErr'].forEach(id=>document.getElementById(id).textContent='');
}
function closeAdrModal(){document.getElementById('adrModalBackdrop').classList.add('hidden');}
document.getElementById('adrModalClose').addEventListener('click',closeAdrModal);
document.getElementById('adrCancelBtn').addEventListener('click',closeAdrModal);
document.getElementById('adrModalBackdrop').addEventListener('click',e=>{if(e.target===document.getElementById('adrModalBackdrop'))closeAdrModal();});
document.getElementById('adrForm').addEventListener('submit',e=>{
  e.preventDefault();let ok=true;['adrMedErr','adrTypeErr','adrDateErr','adrSympErr'].forEach(id=>document.getElementById(id).textContent='');
  [{id:'adrMed',err:'adrMedErr',msg:'Medicine name is required.',fn:v=>v.trim().length>=2},{id:'adrType',err:'adrTypeErr',msg:'Please select reaction type.',fn:v=>v!==''},{id:'adrDate',err:'adrDateErr',msg:'Please select a date.',fn:v=>v!==''},{id:'adrSymptoms',err:'adrSympErr',msg:'Please describe symptoms.',fn:v=>v.trim().length>=3}].forEach(c=>{if(!c.fn(document.getElementById(c.id).value)){document.getElementById(c.err).textContent=c.msg;ok=false;}});
  if(!ok)return;
  const rec={id:Date.now(),phone:currentPhone,medicine:document.getElementById('adrMed').value.trim(),type:document.getElementById('adrType').value,date:document.getElementById('adrDate').value,symptoms:document.getElementById('adrSymptoms').value.trim(),notes:document.getElementById('adrNotes').value.trim(),apptId:document.getElementById('adrAppt').value?parseInt(document.getElementById('adrAppt').value):null};
  adrRecords.push(rec);saveAdr();closeAdrModal();renderAdr();document.getElementById('dAdr').textContent=adrRecords.length;
  if(rec.type==='Severe')toast('Severe ADR recorded! Please consult Dr. Sandeep immediately.','warn');else toast('ADR report saved successfully!','success');
});

// ── PROFILE ───────────────────────────────────
function renderProfile(){
  document.getElementById('profilePhone').textContent='+91 '+currentPhone;
  document.getElementById('profileAppts').textContent=appointments.length;
  document.getElementById('profileAdrs').textContent=adrRecords.length;
  const myRatings=ratings.filter(r=>r.phone===currentPhone);
  document.getElementById('profileRatings').textContent=myRatings.length;
  document.getElementById('profileRatingsList').innerHTML=myRatings.length===0?'<p class="hist-empty">No ratings given yet.</p>':myRatings.map(r=>`<div class="profile-rating-item">${renderStarsHTML(r.rating,true)} <span class="profile-rating-date">${fmtDate(r.date)}</span>${r.feedback?`<div class="profile-rating-fb">"${esc(r.feedback)}"</div>`:''}</div>`).join('');
}

// ── DOCTOR DASHBOARD ──────────────────────────
function renderDocDashboard(){
  const all=getAllAppointments(),allAdr=getAllAdr(),allR=getAllRatings();
  const today=new Date().toISOString().split('T')[0];
  const phones=[...new Set(all.map(a=>a.phone))];
  document.getElementById('docTotalAppt').textContent=all.length;
  document.getElementById('docPending').textContent=all.filter(a=>a.status==='Pending').length;
  document.getElementById('docCompleted').textContent=all.filter(a=>a.status==='Completed').length;
  document.getElementById('docPatients').textContent=phones.length;
  document.getElementById('docAdrTotal').textContent=allAdr.length;
  const avgR=allR.length>0?(allR.reduce((s,r)=>s+r.rating,0)/allR.length).toFixed(1):'—';
  document.getElementById('docAvgRating').textContent=allR.length>0?avgR+'★':'—';
  const todayAppts=all.filter(a=>a.date===today).sort((a,b)=>a.slot.localeCompare(b.slot));
  document.getElementById('docTodayPill').textContent=todayAppts.length;
  renderDocApptRows('docTodayBody',todayAppts,true);
}

// ── DOCTOR ALL APPOINTMENTS ───────────────────
let docApptData=[];
function renderDocAppointments(){docApptData=getAllAppointments().sort((a,b)=>b.date.localeCompare(a.date)||a.slot.localeCompare(b.slot));filterDocAppts();}
function filterDocAppts(){
  const search=(document.getElementById('apptSearch').value||'').toLowerCase();
  const status=document.getElementById('apptStatusFilter').value;
  const date=document.getElementById('apptDateFilter').value;
  let f=docApptData;
  if(search)f=f.filter(a=>a.name.toLowerCase().includes(search)||a.phone.includes(search));
  if(status)f=f.filter(a=>a.status===status);
  if(date)f=f.filter(a=>a.date===date);
  document.getElementById('docApptPill').textContent=f.length+' records';
  renderDocApptRows('docApptBody',f,false);
}
function clearApptFilters(){document.getElementById('apptSearch').value='';document.getElementById('apptStatusFilter').value='';document.getElementById('apptDateFilter').value='';filterDocAppts();}

function renderDocApptRows(tbodyId,list,compact){
  const tbody=document.getElementById(tbodyId);if(!tbody)return;
  if(list.length===0){tbody.innerHTML=`<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-calendar-xmark"></i><p>No appointments found.</p></div></td></tr>`;return;}
  tbody.innerHTML=list.map((a,i)=>`
    <tr>
      <td>${i+1}</td><td><strong>${esc(a.name)}</strong></td><td><span class="phone-tag">+91 ${esc(a.phone)}</span></td>
      <td>${esc(a.age)}</td><td>${esc(a.gender)}</td>
      ${compact?'':`<td>${fmtDate(a.date)}</td>`}
      <td>${esc(a.slot)}</td>
      <td class="notes-cell">${a.notes?esc(a.notes):'<span class="no-notes">—</span>'}</td>
      <td><span class="badge ${a.status.toLowerCase()}">${a.status==='Pending'?'🕐':a.status==='Completed'?'✅':'❌'} ${a.status}</span></td>
      <td class="action-cell">
        ${a.status==='Pending'?`<button class="action-btn done-btn" onclick="docMarkComplete(${a.id},'${a.phone}')"><i class="fa-solid fa-check"></i> Done</button><button class="action-btn cancel-btn" onclick="docCancelAppt(${a.id},'${a.phone}')"><i class="fa-solid fa-xmark"></i></button>`:''}
        ${a.status==='Completed'?`<button class="action-btn" onclick="docMarkPending(${a.id},'${a.phone}')"><i class="fa-solid fa-rotate-left"></i></button>`:''}
      </td>
    </tr>`).join('');
}

function docMarkComplete(id,phone){
  let list=[];try{list=JSON.parse(localStorage.getItem(LS_APPT(phone)))||[];}catch{}
  const a=list.find(x=>x.id===id);if(a){a.status='Completed';localStorage.setItem(LS_APPT(phone),JSON.stringify(list));toast('Marked as completed!','success');}
  if(currentPage==='doc-dashboard')renderDocDashboard();else if(currentPage==='doc-appointments')renderDocAppointments();
}
function docMarkPending(id,phone){
  let list=[];try{list=JSON.parse(localStorage.getItem(LS_APPT(phone)))||[];}catch{}
  const a=list.find(x=>x.id===id);if(a){a.status='Pending';localStorage.setItem(LS_APPT(phone),JSON.stringify(list));toast('Reopened as pending.','info');}
  if(currentPage==='doc-dashboard')renderDocDashboard();else if(currentPage==='doc-appointments')renderDocAppointments();
}
function docCancelAppt(id,phone){
  if(!confirm('Cancel this appointment?'))return;
  let list=[];try{list=JSON.parse(localStorage.getItem(LS_APPT(phone)))||[];}catch{}
  const a=list.find(x=>x.id===id);if(a){a.status='Cancelled';localStorage.setItem(LS_APPT(phone),JSON.stringify(list));toast('Appointment cancelled.','info');}
  if(currentPage==='doc-dashboard')renderDocDashboard();else if(currentPage==='doc-appointments')renderDocAppointments();
}

// ── DOCTOR PATIENTS ───────────────────────────
let patientData=[];
function renderDocPatients(){
  const all=getAllAppointments(),phones=[...new Set(all.map(a=>a.phone))];
  patientData=phones.map(phone=>{
    const appts=all.filter(a=>a.phone===phone);
    const last=[...appts].sort((a,b)=>b.date.localeCompare(a.date))[0];
    let adrList=[];try{adrList=JSON.parse(localStorage.getItem(LS_ADR(phone)))||[];}catch{}
    const myR=getAllRatings().filter(r=>r.phone===phone);
    const avgR=myR.length>0?(myR.reduce((s,r)=>s+r.rating,0)/myR.length).toFixed(1):null;
    return{phone,name:last.name,age:last.age,gender:last.gender,total:appts.length,adrCount:adrList.length,lastDate:last.date,avgRating:avgR};
  });
  filterPatients();
}
function filterPatients(){
  const search=(document.getElementById('patSearch').value||'').toLowerCase();
  const filtered=search?patientData.filter(p=>p.name.toLowerCase().includes(search)||p.phone.includes(search)):patientData;
  const grid=document.getElementById('patientCards');
  if(filtered.length===0){grid.innerHTML=`<div class="empty-state" style="grid-column:1/-1"><i class="fa-solid fa-users"></i><p>No patients found.</p></div>`;return;}
  grid.innerHTML=filtered.map(p=>`
    <div class="patient-card">
      <div class="pc-header">
        <div class="pc-avatar"><i class="fa-solid fa-user"></i></div>
        <div class="pc-info">
          <div class="pc-name">${esc(p.name)}</div>
          <div class="pc-phone"><i class="fa-solid fa-phone"></i> +91 ${esc(p.phone)}</div>
          <div class="pc-meta">${esc(p.gender)} · Age ${esc(p.age)}</div>
          ${p.avgRating?`<div class="pc-rating">${renderStarsHTML(+p.avgRating,true)} <span>${p.avgRating}</span></div>`:''}
        </div>
      </div>
      <div class="pc-stats">
        <div class="pc-stat"><span>${p.total}</span><small>Appointments</small></div>
        <div class="pc-stat"><span>${p.adrCount}</span><small>ADR Reports</small></div>
        <div class="pc-stat"><span>${fmtDate(p.lastDate)}</span><small>Last Visit</small></div>
      </div>
      <div class="pc-footer"><button class="action-btn repeat-btn" onclick="viewPatientHistory('${p.phone}')"><i class="fa-solid fa-clock-rotate-left"></i> View History</button></div>
    </div>`).join('');
}

function viewPatientHistory(phone){
  let appts=[];try{appts=JSON.parse(localStorage.getItem(LS_APPT(phone)))||[];}catch{}
  let adrs=[];try{adrs=JSON.parse(localStorage.getItem(LS_ADR(phone)))||[];}catch{}
  const myR=getAllRatings().filter(r=>r.phone===phone);
  const name=appts.length>0?appts[0].name:`+91 ${phone}`;
  const sorted=[...appts].sort((a,b)=>b.date.localeCompare(a.date));
  const adrSorted=[...adrs].sort((a,b)=>{const o={Severe:0,Moderate:1,Mild:2};return o[a.type]!==o[b.type]?o[a.type]-o[b.type]:b.date.localeCompare(a.date);});
  const bm={Mild:'<span class="adr-badge mild-b">🟢 Mild</span>',Moderate:'<span class="adr-badge mod-b">🟡 Moderate</span>',Severe:'<span class="adr-badge sev-b">�� Severe</span>'};
  document.getElementById('histModalBody').innerHTML=`
    <div class="hist-patient-hdr"><div class="hist-av"><i class="fa-solid fa-user"></i></div><div><div class="hist-name">${esc(name)}</div><div class="hist-phone">+91 ${esc(phone)}</div></div></div>
    <h4 class="hist-section-title"><i class="fa-solid fa-calendar-days"></i> Appointments (${sorted.length})</h4>
    ${sorted.length===0?'<p class="hist-empty">No appointments.</p>':`<div class="tbl-wrap"><table><thead><tr><th>#</th><th>Date</th><th>Time</th><th>Status</th><th>Notes</th></tr></thead><tbody>${sorted.map((a,i)=>`<tr><td>${i+1}</td><td>${fmtDate(a.date)}</td><td>${esc(a.slot)}</td><td><span class="badge ${a.status.toLowerCase()}">${a.status}</span></td><td class="notes-cell">${a.notes?esc(a.notes):'—'}</td></tr>`).join('')}</tbody></table></div>`}
    <h4 class="hist-section-title mt20"><i class="fa-solid fa-pills"></i> ADR Records (${adrSorted.length})</h4>
    ${adrSorted.length===0?'<p class="hist-empty">No ADR records.</p>':`<div class="tbl-wrap"><table><thead><tr><th>#</th><th>Medicine</th><th>Severity</th><th>Date</th><th>Symptoms</th></tr></thead><tbody>${adrSorted.map((r,i)=>`<tr><td>${i+1}</td><td><strong>${esc(r.medicine)}</strong></td><td>${bm[r.type]||r.type}</td><td>${fmtDate(r.date)}</td><td class="notes-cell">${esc(r.symptoms)}</td></tr>`).join('')}</tbody></table></div>`}
    <h4 class="hist-section-title mt20"><i class="fa-solid fa-star"></i> Ratings (${myR.length})</h4>
    ${myR.length===0?'<p class="hist-empty">No ratings given.</p>':myR.map(r=>`<div class="profile-rating-item">${renderStarsHTML(r.rating,true)} <span class="profile-rating-date">${fmtDate(r.date)}</span>${r.feedback?`<div class="profile-rating-fb">"${esc(r.feedback)}"</div>`:''}</div>`).join('')}`;
  document.getElementById('histModalBackdrop').classList.remove('hidden');
}
document.getElementById('histModalClose').addEventListener('click',()=>document.getElementById('histModalBackdrop').classList.add('hidden'));
document.getElementById('histModalBackdrop').addEventListener('click',e=>{if(e.target===document.getElementById('histModalBackdrop'))document.getElementById('histModalBackdrop').classList.add('hidden');});

// ── DOCTOR ADR ────────────────────────────────
let docAdrData=[];
function renderDocAdr(){
  docAdrData=getAllAdr();
  const mild=docAdrData.filter(r=>r.type==='Mild').length,mod=docAdrData.filter(r=>r.type==='Moderate').length,sev=docAdrData.filter(r=>r.type==='Severe').length;
  document.getElementById('docAdrMild').textContent=mild;document.getElementById('docAdrMod').textContent=mod;document.getElementById('docAdrSev').textContent=sev;
  const al=document.getElementById('docSevereAlert');if(sev>0){al.classList.remove('hidden');document.getElementById('docSevereAlertText').textContent=` ${sev} severe reaction(s) detected. Immediate attention required.`;}else al.classList.add('hidden');
  filterDocAdr();
}
function filterDocAdr(){
  const search=(document.getElementById('adrSearchDoc').value||'').toLowerCase();
  const sev=document.getElementById('adrSevFilter').value;
  let f=docAdrData;if(search)f=f.filter(r=>r.phone.includes(search)||r.medicine.toLowerCase().includes(search));if(sev)f=f.filter(r=>r.type===sev);
  const sorted=[...f].sort((a,b)=>{const o={Severe:0,Moderate:1,Mild:2};return o[a.type]!==o[b.type]?o[a.type]-o[b.type]:b.date.localeCompare(a.date);});
  const grid=document.getElementById('docAdrGrid'),empty=document.getElementById('docAdrEmpty');
  grid.querySelectorAll('.adr-card').forEach(c=>c.remove());
  if(sorted.length===0){empty.style.display='flex';return;}empty.style.display='none';
  sorted.forEach(r=>grid.appendChild(buildAdrCard(r,true)));
}
function clearAdrFilters(){document.getElementById('adrSearchDoc').value='';document.getElementById('adrSevFilter').value='';filterDocAdr();}

// ── DOCTOR RATINGS ────────────────────────────
let docRatingsData=[];
function renderDocRatings(){
  docRatingsData=getAllRatings();
  const total=docRatingsData.length;
  if(total===0){document.getElementById('rsAvg').textContent='—';document.getElementById('rsStars').innerHTML='';document.getElementById('rsCount').textContent='0 reviews';document.getElementById('rsBars').innerHTML='';document.getElementById('docRatingsGrid').innerHTML='<div class="adr-empty"><i class="fa-solid fa-star"></i><p>No ratings yet.</p></div>';return;}
  const avg=docRatingsData.reduce((s,r)=>s+r.rating,0)/total;
  document.getElementById('rsAvg').textContent=avg.toFixed(1);
  document.getElementById('rsStars').innerHTML=renderStarsHTML(avg);
  document.getElementById('rsCount').textContent=total+' review'+(total!==1?'s':'');
  const bars=[5,4,3,2,1].map(n=>{const c=docRatingsData.filter(r=>r.rating===n).length;const pct=total>0?Math.round(c/total*100):0;return`<div class="rs-bar-row"><span>${n}★</span><div class="rs-bar-track"><div class="rs-bar-fill" style="width:${pct}%"></div></div><span>${c}</span></div>`;}).join('');
  document.getElementById('rsBars').innerHTML=bars;
  filterDocRatings();
}
function filterDocRatings(){
  const sort=document.getElementById('ratingSortFilter').value;
  const star=document.getElementById('ratingStarFilter').value;
  let f=[...docRatingsData];
  if(star)f=f.filter(r=>r.rating===+star);
  if(sort==='newest')f.sort((a,b)=>b.id-a.id);else if(sort==='highest')f.sort((a,b)=>b.rating-a.rating);else f.sort((a,b)=>a.rating-b.rating);
  const grid=document.getElementById('docRatingsGrid');
  if(f.length===0){grid.innerHTML='<div class="adr-empty"><i class="fa-solid fa-star"></i><p>No ratings match filter.</p></div>';return;}
  grid.innerHTML=f.map(r=>`
    <div class="rating-card">
      <div class="rc-header">
        <div class="rc-avatar"><i class="fa-solid fa-user"></i></div>
        <div><div class="rc-phone">+91 ${esc(r.phone)}</div><div class="rc-date">${fmtDate(r.date)}</div></div>
        <div class="rc-stars">${renderStarsHTML(r.rating)}</div>
      </div>
      ${r.feedback?`<div class="rc-feedback">"${esc(r.feedback)}"</div>`:'<div class="rc-feedback no-feedback">No written feedback</div>'}
    </div>`).join('');
}
function clearRatingFilters(){document.getElementById('ratingSortFilter').value='newest';document.getElementById('ratingStarFilter').value='';filterDocRatings();}

// ── EXPORT CSV ────────────────────────────────
function exportAppointments(){
  const all=getAllAppointments();
  if(all.length===0){toast('No appointments to export.','info');return;}
  const rows=[['#','Name','Phone','Age','Gender','Date','Time','Doctor','Status','Notes'],...all.map((a,i)=>[i+1,a.name,'+91'+a.phone,a.age,a.gender,a.date,a.slot,a.doctor,a.status,a.notes||''])];
  const csv=rows.map(r=>r.map(v=>`"${String(v).replace(/"/g,'""')}"`).join(',')).join('\n');
  const blob=new Blob([csv],{type:'text/csv'});const url=URL.createObjectURL(blob);
  const a=document.createElement('a');a.href=url;a.download='mahadev_appointments.csv';a.click();URL.revokeObjectURL(url);
  toast('Appointments exported as CSV!','success');
}

// ── HELPERS ───────────────────────────────────
function esc(s){return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function fmtDate(d){if(!d)return'—';const[y,m,day]=d.split('-');const months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];return`${day} ${months[+m-1]} ${y}`;}

window.addEventListener('load',()=>{setTimeout(()=>{if(!currentPhone)return;initHome();},200);});

async function sendBookingConfirmationSms(appt) {
  if (!SMS_API) return;
  try {
    const res = await fetch(SMS_API, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action:           'book',
        phone:            appt.phone,
        name:             appt.name,
        age:              appt.age,
        gender:           appt.gender,
        date:             appt.date,
        slot:             appt.slot,
        notes:            appt.notes || '',
        notify_sms:       appt.notifySms ? 1 : 0,
        notify_whatsapp:  appt.notifyWa  ? 1 : 0,
      }),
    });
    const data = await res.json();
    if (data.sms_sent)      console.log('[Notify] Confirmation SMS sent. SID:', data.sms_sid);
    if (data.whatsapp_sent) console.log('[Notify] Confirmation WhatsApp sent. SID:', data.wa_sid);
    if (!data.sms_sent && !data.whatsapp_sent) console.warn('[Notify] Confirmation delivery failed:', data.message);
  } catch (err) {
    console.warn('[Notify] API call failed:', err.message);
  }
}
