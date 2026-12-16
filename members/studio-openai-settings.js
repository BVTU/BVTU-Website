const connectionStatus=document.getElementById('connectionStatus');
const connectButton=document.getElementById('connectButton');
const apiKey=document.getElementById('apiKey');
const connectionToken=document.querySelector('meta[name="editor-token"]').content;
async function connectionRequest(action,data){const r=await fetch('campaign-studio-ai.php?action='+action,{method:data?'POST':'GET',headers:{'X-Editor-Token':connectionToken,...(data?{'Content-Type':'application/json'}:{})},...(data?{body:JSON.stringify(data)}:{})});const value=await r.json();if(!r.ok)throw Error(value.error);return value;}
connectionRequest('settings').then(r=>connectionStatus.textContent=r.configured?'OpenAI is configured. You can replace the key below.':'OpenAI is not connected yet.').catch(e=>connectionStatus.textContent=e.message);
document.getElementById('connectForm').onsubmit=async e=>{e.preventDefault();connectButton.disabled=true;apiKey.disabled=true;connectionStatus.textContent='Checking the API key…';try{await connectionRequest('connect',{key:apiKey.value.trim()});apiKey.value='';connectionStatus.textContent='OpenAI connected. Return to Copy Studio to generate your first campaign.';}catch(e){connectionStatus.textContent=e.message;}finally{connectButton.disabled=false;apiKey.disabled=false;}};
