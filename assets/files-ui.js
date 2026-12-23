(function(){
function closeMenus(except){document.querySelectorAll('.pwr-files-more[open]').forEach(function(d){if(d!==except){d.removeAttribute('open');}});}
document.addEventListener('click',function(e){var d=e.target.closest&&e.target.closest('.pwr-files-more');closeMenus(d||null);});
document.addEventListener('keydown',function(e){if(e.key==='Escape'){closeMenus(null);}});

document.querySelectorAll('[data-pwr-files]').forEach(function(box){
 var form=box.querySelector('[data-pwr-upload]');
 if(form){
  var drop=form.querySelector('.pwr-files-drop'),input=form.querySelector('input[type=file]'),msg=form.querySelector('.pwr-files-up-msg');
  var max=parseInt(box.getAttribute('data-max'),10)||0;
  var say=function(t,bad){msg.hidden=!t;msg.textContent=t||'';msg.className='pwr-files-up-msg'+(bad?' is-err':'');};
  var go=function(){
   var big=[];for(var i=0;i<input.files.length;i++){if(max&&input.files[i].size>max){big.push(input.files[i].name);}}
   if(big.length){say('Too big: '+big.join(', ')+'. The limit is '+(Math.round(max/104857.6)/10)+' MB for one file.',true);input.value='';return;}
   if(!input.files.length){return;}
   say('Uploading '+input.files.length+(input.files.length===1?' file':' files')+'...',false);drop.classList.add('is-busy');form.submit();
  };
  input.addEventListener('change',go);
  ['dragenter','dragover'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.add('is-over');});});
  ['dragleave','drop'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.remove('is-over');});});
  drop.addEventListener('drop',function(e){if(e.dataTransfer&&e.dataTransfer.files&&e.dataTransfer.files.length){try{input.files=e.dataTransfer.files;go();}catch(x){}}});
 }

 var bulk=box.querySelector('[data-pwr-bulk]');
 if(bulk){
  var picks=[].slice.call(box.querySelectorAll('[data-pwr-pick]')),all=bulk.querySelector('[data-pwr-all]'),count=bulk.querySelector('[data-pwr-count]'),act=bulk.querySelector('[data-pwr-bulkact]');
  var sync=function(){
   var n=picks.filter(function(c){return c.checked;}).length;
   act.hidden=n===0;count.textContent=n?n+(n===1?' selected':' selected'):'';
   all.checked=n>0&&n===picks.length;all.indeterminate=n>0&&n<picks.length;
   picks.forEach(function(c){var r=c.closest('.pwr-files-row');if(r){r.classList.toggle('is-picked',c.checked);}});
  };
  all.addEventListener('change',function(){picks.forEach(function(c){c.checked=all.checked;});sync();});
  picks.forEach(function(c){c.addEventListener('change',sync);});
  bulk.addEventListener('submit',function(e){
   var b=e.submitter;
   if(b&&b.getAttribute('data-pwr-confirm')){
    var n=picks.filter(function(c){return c.checked;}).length;
    if(!n||!window.confirm('Delete '+n+(n===1?' selected item':' selected items')+'? Folders are deleted with everything inside them. This cannot be undone.')){e.preventDefault();}
   }
  });
  sync();
 }
});

var items=[].slice.call(document.querySelectorAll('[data-pwr-view]'));
if(items.length){
 var ov=null,idx=0,last=null;
 var show=function(i){
  idx=(i+items.length)%items.length;var a=items[idx];
  ov.querySelector('img').src=a.getAttribute('href');ov.querySelector('img').alt=a.getAttribute('data-name')||'';
  ov.querySelector('.pwr-files-lb-name').textContent=a.getAttribute('data-name')||'';
  ov.querySelector('.pwr-files-lb-dl').href=a.getAttribute('data-pwr-view');
  ov.querySelector('.pwr-files-lb-nav').hidden=items.length<2;
 };
 var close=function(){if(!ov){return;}document.removeEventListener('keydown',key);ov.remove();ov=null;document.body.style.overflow='';if(last){last.focus();}};
 var key=function(e){if(e.key==='Escape'){close();}else if(e.key==='ArrowLeft'){show(idx-1);}else if(e.key==='ArrowRight'){show(idx+1);}};
 var open=function(i){
  last=document.activeElement;
  ov=document.createElement('div');ov.className='pwr-files-lb';ov.setAttribute('role','dialog');ov.setAttribute('aria-modal','true');ov.setAttribute('aria-label','Image preview');
  ov.innerHTML='<div class="pwr-files-lb-bar"><span class="pwr-files-lb-name"></span><span class="pwr-files-lb-tools"><a class="pwr-files-btn is-sm pwr-files-lb-dl" download>Download</a><button type="button" class="pwr-files-lb-x" aria-label="Close">&times;</button></span></div><div class="pwr-files-lb-stage"><span class="pwr-files-lb-nav"><button type="button" class="pwr-files-lb-prev" aria-label="Previous image">&#8249;</button><button type="button" class="pwr-files-lb-next" aria-label="Next image">&#8250;</button></span><img alt=""></div>';
  document.body.appendChild(ov);document.body.style.overflow='hidden';
  ov.querySelector('.pwr-files-lb-x').addEventListener('click',close);
  ov.querySelector('.pwr-files-lb-prev').addEventListener('click',function(){show(idx-1);});
  ov.querySelector('.pwr-files-lb-next').addEventListener('click',function(){show(idx+1);});
  ov.addEventListener('click',function(e){if(e.target===ov||e.target.classList.contains('pwr-files-lb-stage')){close();}});
  document.addEventListener('keydown',key);show(i);ov.querySelector('.pwr-files-lb-x').focus();
 };
 items.forEach(function(a,i){a.addEventListener('click',function(e){if(e.metaKey||e.ctrlKey||e.shiftKey||e.button===1){return;}e.preventDefault();open(i);});});
}
})();
