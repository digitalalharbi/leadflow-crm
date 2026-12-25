// The apps screen opened on a provider (the "drawer" of the integrations board), before and after, at 390 and 320. usage: node shots3.mjs <tag> <base>
import { chromium } from '/home/claude/wt/radical-admin/frontend/node_modules/@playwright/test/index.mjs'
const [,, tag, base] = process.argv
const API='http://127.0.0.1:18731', OUT='/home/claude/wt/radical-admin/docs/redesign/radical-admin/'
const H={'Content-Type':'application/json',Accept:'application/json'}
let token
for (let i=0;i<6&&!token;i++){ const r=await fetch(API+'/api/v1/platform/auth/login',{method:'POST',headers:H,body:JSON.stringify({email:'owner@e2e.test',password:'Password123!'})}); const j=await r.json().catch(()=>({})); token=j.data?.token; console.log('login',r.status,token?'token':'NO TOKEN'); if(!token) await new Promise(r=>setTimeout(r,15000)) }
if(!token) process.exit(5)
for (const w of [390,320]) {
  const b=await chromium.launch({executablePath:process.env.CHROME,args:['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--js-flags=--max-old-space-size=512']})
  const ctx=await b.newContext({viewport:{width:w,height:w===390?844:700},locale:'ar-SA'})
  await ctx.addInitScript(t=>{localStorage.setItem('leadflow.token',t);localStorage.setItem('leadflow.appearance','light')},token)
  await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/,rt=>rt.abort())
  const p=await ctx.newPage()
  await p.goto(base+'/platform/apps',{waitUntil:'load',timeout:150000}).catch(()=>{})
  await p.waitForTimeout(8000)
  const tile=p.locator('[data-testid^="app-tile-"]').first()
  if (await tile.count()) { await tile.click({timeout:10000}).catch(()=>{}); await p.waitForTimeout(2500) } else console.log('no tile in',tag)
  console.log(tag,w,'hscroll=',await p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth))
  await p.screenshot({path:OUT+`${tag}-platform_apps_open-${w}.png`,fullPage:true,animations:'disabled',timeout:120000})
  await b.close()
}
