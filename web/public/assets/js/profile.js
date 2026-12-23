(() => {
  'use strict';
  const $=id=>document.getElementById('profile-'+id),api=window.strideAuth;
  if(!$('page'))return;
  let owner='',generation=0,stored=null,busy=false,dirty=false,pending=null,checked=false;
  const current=()=>String(api.getUser()?.id||'');
  const trim=s=>s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g,'');
  const message=(text,error=false)=>{$('status').textContent=text;$('status').className=error?'field-error':'';};
  function values(){const raw=$('name').value,name=trim(raw);if(/[\x00-\x1f\x7f]/.test(raw)||Array.from(name).length<1||Array.from(name).length>100)throw {field:'name',message:'Use 1–100 characters without control characters.'};let age;try{age=window.strideAge.parse($('age').value);}catch(e){throw {field:'age',message:e.message};}return {display_name:name,age};}
  function changes(){const v=values(),body={};if(v.display_name!==stored.display_name)body.display_name=v.display_name;if(v.age!==stored.age)body.age=v.age;return body;}
  function controls(){let changed=false;try{changed=!!stored&&Object.keys(changes()).length>0;}catch{changed=true;}
    $('page').setAttribute('aria-busy',String(busy));for(const id of ['name','age'])$(id).disabled=busy||!stored||!owner||!!pending;
    $('save').disabled=busy||!stored||!owner||!!pending||!changed;$('save').textContent=busy?'Please wait…':'Save changes';
    $('reconfirm').hidden=!stored||stored.age===null;$('reconfirm').disabled=busy||changed||!!pending;
    $('reconfirm-help').hidden=!stored||stored.age===null||!changed;
    $('refresh').disabled=busy||!owner;$('retry').disabled=busy||!pending||!checked;$('cancel-retry').disabled=busy||!checked;
    $('recovery').hidden=!pending;
  }
  function snapshot(user){if(String(user?.id)!==owner||typeof user.display_name!=='string'||typeof user.email!=='string'||!(user.age===null||Number.isInteger(user.age)&&user.age>=0&&user.age<=130))throw Error();stored=user;
    $('email').value=user.email;$('confirmed').textContent=user.age_confirmed_at?'Age last confirmed: '+new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Kuala_Lumpur',dateStyle:'medium',timeStyle:'short'}).format(new Date(user.age_confirmed_at))+' MYT':'No age confirmation recorded.';
    $('snapshot').textContent=`Currently saved: ${user.display_name} · Age ${user.age===null?'not provided':user.age}. ${$('confirmed').textContent}`;
    api.updateProfile?.(user);
  }
  function fill(){ $('name').value=stored.display_name;$('age').value=stored.age===null?'':String(stored.age);dirty=false; }
  async function read(){const r=await api.request('/api/profile',{cache:'no-store',signal:AbortSignal.timeout(20000)});if(!r.ok)throw {status:r.status};if(String(r.result.data.user?.id)!==owner)throw {status:409};return r.result.data.user;}
  function expired(){reset('');message('Your account session changed. Sign in again to view your profile.',true);}
  async function load(){if(!owner||busy)return;const ticket=generation;busy=true;controls();message(pending?'Save status unknown. Checking the saved profile…':'Loading your profile…');
    try{const user=await read();if(ticket!==generation||owner!==current())return;snapshot(user);if(!dirty&&!pending)fill();checked=true;$('refresh').hidden=true;message(pending?'Saved profile checked. Your attempted changes are kept. Matching values do not prove the earlier request completed; review the confirmation time before retrying.':'');}
    catch(e){if(ticket===generation){if([401,409].includes(e.status)){expired();return;}checked=false;$('refresh').hidden=false;message(pending?'Save status unknown. Could not check saved values. Check saved profile before retrying.':'Could not load your profile. Your entries are kept.',true);}}
    finally{if(ticket===generation){busy=false;controls();}}
  }
  async function send(body){if(busy||!owner)return;const ticket=generation;let sent=false;busy=true;controls();message('Saving changes…');
    try{await api.prepareCsrf();if(ticket!==generation||owner!==current())return;await read();if(ticket!==generation||owner!==current())return;
      sent=true;const r=await api.request('/api/profile',{method:'PATCH',body:JSON.stringify(body),signal:AbortSignal.timeout(20000)});if(ticket!==generation||owner!==current())return;
      if(!r.ok){if(r.status===401){expired();return;}if([400,403,413,415,422].includes(r.status)){pending=null;message(r.status===403?'Your secure session changed. Choose Save changes to try again.':r.result.error?.message||'Check your entries.',true);for(const [field,text] of Object.entries(r.result.error?.fields||{})){const id=field==='display_name'?'name':field==='age'?'age':null;if(id){$(id+'-error').textContent=text;$(id).setAttribute('aria-invalid','true');}}return;}throw Error();}
      snapshot(r.result.data.user);pending=null;checked=false;fill();$('refresh').hidden=true;message(Object.keys(body).length===1&&body.age!==undefined&&body.age!==null?'Age confirmed.':'Profile saved.');
    }catch(e){if(ticket===generation){if([401,409].includes(e.status)){expired();return;}if(sent){pending={owner,body:{...body}};checked=false;}else{message('Could not prepare the save. Your entries are kept.',true);$('refresh').hidden=false;}}}
    finally{if(ticket===generation){busy=false;controls();if(pending)await load();}}
  }
  $('form').addEventListener('submit',e=>{e.preventDefault();if(busy||pending||!stored)return;for(const id of ['name','age']){$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');}try{const body=changes();if(Object.keys(body).length)return send(body);}catch(e){$(e.field+'-error').textContent=e.message;$(e.field).setAttribute('aria-invalid','true');$(e.field).focus();}});
  for(const id of ['name','age'])$(id).addEventListener('input',()=>{dirty=true;$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');controls();});
  $('reconfirm').onclick=()=>{if(!busy&&!pending&&stored?.age!==null&&Object.keys(changes()).length===0)return send({age:stored.age});};
  $('retry').onclick=()=>{if(checked&&pending?.owner===owner)return send(pending.body);};
  $('cancel-retry').onclick=()=>{pending=null;checked=false;message('Your entries are kept. Save changes when you are ready.');controls();};
  $('refresh').onclick=load;
  function reset(account=current()){generation++;owner=account;stored=null;busy=dirty=checked=false;pending=null;for(const id of ['name','age','email'])$(id).value='';for(const id of ['name','age']){$(id+'-error').textContent='';$(id).removeAttribute('aria-invalid');}$('confirmed').textContent=$('snapshot').textContent='';$('refresh').hidden=true;message('');controls();if(owner&&location.hash==='#profile')load();}
  window.addEventListener('stride-user',()=>reset());window.addEventListener('hashchange',()=>{if(location.hash==='#profile'&&!stored)load();});window.addEventListener('beforeunload',e=>{if(owner&&(dirty||pending)){e.preventDefault();e.returnValue='';}});reset();
})();

