// Appearance only. This browser preference never changes account or record data.
(() => {
  'use strict';
  const root=document.documentElement, key='stride:appearance:v1';
  const dark=window.matchMedia('(prefers-color-scheme: dark)'), reduced=window.matchMedia('(prefers-reduced-motion: reduce)');
  let preference={theme:'system',motion:true}, saved=true;
  try{const p=JSON.parse(localStorage.getItem(key));if(p){if(['light','dark','system'].includes(p.theme))preference.theme=p.theme;preference.motion=p.motion!==false;}}catch{saved=false;}
  function apply(){root.dataset.theme=preference.theme==='system'?(dark.matches?'dark':'light'):preference.theme;root.dataset.motion=preference.motion&&!reduced.matches?'on':'off';}
  function sync(){
    const select=document.getElementById('appearance-theme'),motion=document.getElementById('appearance-motion');if(!select)return;
    select.value=preference.theme;motion.checked=preference.motion;motion.disabled=reduced.matches;
    document.getElementById('appearance-note').textContent=reduced.matches?'Your device requests reduced motion. Animations are off.':'Changes apply immediately and are remembered on this browser.';
    document.getElementById('appearance-status').textContent=saved?'': 'Your choice applies now, but this browser could not save it.';
  }
  function store(){try{localStorage.setItem(key,JSON.stringify(preference));saved=true;}catch{saved=false;}apply();sync();if(saved)document.getElementById('appearance-status').textContent=`${root.dataset.theme==='dark'?'Dark':'Light'} theme applied. Motion ${root.dataset.motion==='on'?'on':'off'}.`;}
  apply();
  dark.addEventListener('change',()=>{apply();sync();});reduced.addEventListener('change',()=>{apply();sync();});
  document.addEventListener('DOMContentLoaded',()=>{
    sync();document.getElementById('appearance-theme').addEventListener('change',e=>{preference.theme=e.target.value;store();});
    document.getElementById('appearance-motion').addEventListener('change',e=>{preference.motion=e.target.checked;store();});
    const panel=document.getElementById('appearance');
    document.getElementById('appearance-close').onclick=()=>{panel.open=false;panel.querySelector('summary').focus();};
    panel.addEventListener('keydown',e=>{if(e.key==='Escape'){panel.open=false;panel.querySelector('summary').focus();}});
  });
})();
