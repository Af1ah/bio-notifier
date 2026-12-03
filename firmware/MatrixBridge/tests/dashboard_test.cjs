const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),path=require('node:path');
const html=fs.readFileSync(process.argv[2]||path.join(__dirname,'../main/index.html'),'utf8');
const matrix=html.slice(html.indexOf('function matrixUrl('),html.indexOf('let targetTouched='));
const launch=html.slice(html.indexOf('async function openMatrix('),html.indexOf("$('troubleshootLaunch').onclick"));
function setup(options={}) {
 const nodes=new Map(),state={writes:0,urls:[],payloads:[]};
 const get=id=>{if(!nodes.has(id))nodes.set(id,{value:id==='protocol'?(options.protocol||'http'):id==='deviceType'?(options.kind||'matrix'):'',textContent:'',disabled:false,hidden:true});return nodes.get(id);};
 const context={URL,Error,location:{href:'http://192.168.1.10/',hostname:'192.168.1.10',assign:url=>state.urls.push(url)},window:{open:()=>{throw Error('Popup must not be used');}},$:get,write:async(path,body)=>{state.writes++;state.payloads.push(JSON.parse(body));if(options.hold)await options.hold;if(options.fail)throw Error('Device unreachable');},read:async()=>({connected:true,relay_ready:true,relay_target:options.target||'192.168.1.14',relay_port:options.mismatchPort||((options.protocol||'http')==='https'?443:80),device_type:options.kind||'matrix'})};
 vm.createContext(context);vm.runInContext('let openingMatrix=false,targetTouched=false;'+matrix+launch,context);return {context,state,get};
}
(async()=>{
 let t=setup();await t.context.openMatrix('192.168.1.14');assert.deepEqual(t.state.urls,['http://192.168.1.10:8080/home.html']);assert.equal(t.state.writes,1);
 t=setup({fail:true});await t.context.openMatrix('192.168.1.14');assert.equal(t.state.urls.length,0);assert.equal(t.get('troubleshootLaunch').hidden,false);
 t=setup({target:'192.168.1.15'});await t.context.openMatrix('192.168.1.14');assert.equal(t.state.urls.length,0);assert.match(t.get('relayMessage').textContent,/not ready/);
 t=setup();await t.context.openMatrix('192.168.1.255');assert.equal(t.state.writes,0);
 let release;const hold=new Promise(resolve=>release=resolve);t=setup({hold});const first=t.context.openMatrix('192.168.1.14');await t.context.openMatrix('192.168.1.14');assert.equal(t.state.writes,1);release();await first;assert.equal(t.state.urls.length,1);
 t=setup({kind:'hikvision',protocol:'https',target:'192.168.29.130'});await t.context.openMatrix('192.168.29.130');assert.deepEqual(t.state.urls,['https://192.168.1.10:8080/doc/index.html']);assert.deepEqual(t.state.payloads,[{ip:'192.168.29.130',protocol:'https',device_type:'hikvision'}]);
 t=setup({kind:'hikvision',protocol:'https',target:'192.168.29.130',mismatchPort:80});await t.context.openMatrix('192.168.29.130');assert.equal(t.state.urls.length,0);
 t=setup({kind:'hikvision',protocol:'http',target:'192.168.1.200'});await t.context.openMatrix('192.168.1.200');assert.equal(t.state.writes,1);assert.deepEqual(t.state.urls,['http://192.168.1.10:8080/doc/index.html']);
 assert.equal(html.includes('id="relayLink"'),false);assert.ok(html.includes('id="diagnosticsPage"'));
 console.log('PASS: popup-independent launch, port preservation, failure guards, target mismatch, input validation, duplicate-click protection');
})().catch(error=>{console.error(error);process.exitCode=1;});
