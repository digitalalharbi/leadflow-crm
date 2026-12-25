// Variant + interaction shots (after only). usage: node shots2.mjs <base>
import { chromium } from '/home/claude/wt/radical-admin/frontend/node_modules/@playwright/test/index.mjs'
import { existsSync } from 'node:fs'
const [,, base] = process.argv
const API='http://127.0.0.1:18731', OUT='/home/claude/wt/radical-admin/docs/redesign/radical-admin/'
const H={'Content-Type':'application/json',Accept:'application/json'}
const token=(await (await fetch(API+'/api/v1/platform/auth/login',{method:'POST',headers:H,body:JSON.stringify({email:'owner@e2e.test',password:'Password123!'})})).json()).data?.token
const tenants=(await (await fetch(API+'/api/v1/super-admin/tenants',{headers:{...H,Authorization:'Bearer '+token}})).json()).data
const list=Array.isArray(tenants)?tenants:(tenants?.data??[])
const tid2=(list[1]?.uuid??list[1]?.id); const tid=list[0]?.uuid??list[0]?.id; console.log('tenant id',tid,'count',list.length)
// A live, clearly labelled demo support session so the end-session confirm can be shot.
if (tid) { const r=await fetch(API+'/api/v1/super-admin/tenants/'+tid+'/impersonate',{method:'POST',headers:{...H,Authorization:'Bearer '+token},body:JSON.stringify({reason:'تجريبي - لقطة شاشة'})}); console.log('impersonate',r.status) }
const routes=['/platform','/platform/services','/platform/usage','/platform/audit','/platform/apps','/platform/plans','/platform/settings','/platform/security','/platform/queues','/platform/support','/platform/business']
const jobs=[]
for (const [tag,w,h,mode,dir] of [['320',320,700,'light','rtl'],['768',768,1000,'light','rtl'],['dark390',390,844,'dark','rtl'],['ltr390',390,844,'light','ltr']])
  for (const r of routes) jobs.push({tag,w,h,mode,dir,route:r,name:'after-'+(r.replace(/[^a-z0-9]+/gi,'_').replace(/^_|_$/g,'')||'home')+'-'+tag})
for (const [tag,w,h,mode,dir] of [['320',320,700,'light','rtl'],['768',768,1000,'light','rtl'],['dark390',390,844,'dark','rtl'],['ltr390',390,844,'light','ltr']]) if (tid) jobs.push({tag,w,h,mode,dir,route:'/platform/companies/'+tid,name:'after-company-'+tag})
if (tid) jobs.push({tag:'1440',w:1440,h:900,mode:'light',dir:'rtl',route:'/platform/companies/'+tid,name:'after-company-access-1440',seq:['access-fold-toggle'],full:true},{tag:'1440',w:1440,h:900,mode:'light',dir:'rtl',route:'/platform/companies/'+(tid2??tid),name:'after-sheet-module-remove-1440',seq:['user-modules-first','user-module-first']},{tag:'1440',w:1440,h:900,mode:'light',dir:'rtl',route:'/platform/companies/'+tid,name:'after-company-1440'},{tag:'390',w:390,h:844,mode:'light',dir:'rtl',route:'/platform/companies/'+tid,name:'after-company-390'})
const clicks=[ // interaction shots: [name, route, testid click sequence]
 ['sheet-plan-edit','/platform/plans',['plan-edit-first']],
 ['sheet-settings-confirm','/platform/settings',['dirty','settings-save']],
 ['sheet-support-revoke','/platform/support',['support-revoke-first']],
]
for (const [n,r,seq] of clicks) jobs.push({tag:'1440',w:1440,h:900,mode:'light',dir:'rtl',route:r,name:'after-'+n+'-1440',seq})
const launch=()=>chromium.launch({executablePath:process.env.CHROME,args:['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--js-flags=--max-old-space-size=512']})
for (const j of jobs){
  const path=OUT+j.name+'.png'; if(existsSync(path))continue
  for(let a=1;a<=3;a++){let b;try{
    b=await launch()
    const ctx=await b.newContext({viewport:{width:j.w,height:j.h},locale:j.dir==='ltr'?'en-US':'ar-SA'})
    await ctx.addInitScript(([t,m,d])=>{localStorage.setItem('leadflow.token',t);localStorage.setItem('leadflow.appearance',m);if(d==='ltr')localStorage.setItem('leadflow.locale','en')},[token,j.mode,j.dir])
    await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/,rt=>rt.abort())
    const p=await ctx.newPage()
    await p.goto(base+j.route,{waitUntil:'load',timeout:150000}).catch(()=>{})
    await p.waitForTimeout(9000)
    console.log(j.name,'title',(await p.locator('body').innerText().catch(()=>'')).slice(0,80).replace(/\n/g,' '))
    for(const id of j.seq??[]){
      if(id==='dirty'){const i=p.locator('[data-testid="settings-grid"] input[type=text],[data-testid="settings-grid"] input:not([type])').first();if(await i.count()){await i.fill('x'+Date.now()%1000)};await p.waitForTimeout(500);continue}
      const pre={'support-revoke-first':'support-revoke-','plan-edit-first':'plan-edit-','user-modules-first':'user-modules-','user-module-first':'user-module-'}[id];const el=pre?p.locator(`button[data-testid^="${pre}"]`).first():p.getByTestId(id);if(pre)await el.waitFor({timeout:30000}).catch(()=>{})
      if(await el.count()){await el.click({timeout:10000}).catch(()=>{});await p.waitForTimeout(1500)} else console.log('missing',id)
    }
    const over=await p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth)
    await p.screenshot({path,fullPage:!j.seq||j.full,animations:'disabled',timeout:120000})
    console.log(j.name,'hscroll=',over);await b.close();break
  }catch(e){console.log('retry',j.name,a,String(e.message).slice(0,60));try{await b?.close()}catch{}}}
}
