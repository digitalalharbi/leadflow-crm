// The owner board with service events in the priority, at 390 and 320. usage: node shots5.mjs <base>
import { chromium } from '/home/claude/wt/radical-admin/frontend/node_modules/@playwright/test/index.mjs'
const [,, base] = process.argv
const API='http://127.0.0.1:18731', OUT='/home/claude/wt/radical-admin/docs/redesign/radical-admin/'
const H={'Content-Type':'application/json',Accept:'application/json'}
let token
for (let i=0;i<6&&!token;i++){ const r=await fetch(API+'/api/v1/platform/auth/login',{method:'POST',headers:H,body:JSON.stringify({email:'owner@e2e.test',password:'Password123!'})}); token=(await r.json().catch(()=>({}))).data?.token; console.log('login',r.status,token?'token':'NO TOKEN'); if(!token) await new Promise(r=>setTimeout(r,15000)) }
if(!token) process.exit(5)
const shots=[['priority','/platform?reason=sync_failed'],['priority-all','/platform'],]; const _unused=[['business','/platform/business'],['services','/platform/services'],['queues','/platform/queues'],['usage','/platform/usage'],['companies-trialing','/platform?status=trialing'],['support','/platform/support']]
for (const w of [390,320]) for (const [name,route] of shots) {
  const b=await chromium.launch({executablePath:process.env.CHROME,args:['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--js-flags=--max-old-space-size=512']})
  const ctx=await b.newContext({viewport:{width:w,height:w===390?844:700},locale:'ar-SA'})
  await ctx.addInitScript(t=>{localStorage.setItem('leadflow.token',t);localStorage.setItem('leadflow.appearance','light')},token)
  await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/,rt=>rt.abort())
  const p=await ctx.newPage()
  await p.goto(base+route,{waitUntil:'load',timeout:150000}).catch(()=>{})
  await p.waitForTimeout(9000)
  if (name==='priority-all') { await p.getByTestId('org-sort-priority').click().catch(()=>{}); await p.waitForTimeout(4000) }
  console.log(name,w,'hscroll=',await p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth))
  await p.screenshot({path:OUT+`after3-platform_${name.replace(/-/g,'_')}-${w}.png`,fullPage:true,animations:'disabled',timeout:120000})
  await b.close()
}
