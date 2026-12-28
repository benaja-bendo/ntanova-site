import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { dansChrome, largeur, site } from './chrome.mjs';
import { fichier } from './environnement.mjs';

const pages = {
  accueil: '/', liste: '/ecoles/?q=anglais+soir', classe: '/ecoles/?q=CM2',
  centre: '/ecoles/700001/', grande: '/ecoles/700005/', carte: '/ecoles/?vue=carte',
};
const autres = ['/villes/', '/ecoles/pointe-noire/', '/orienter/', '/donnees/', '/methode/',
  '/a-propos/', '/contact/', '/contribuer/', '/confidentialite/', '/mentions-legales/',
  '/pour-les-ecoles/', '/demo/fiche-ecole/', '/guide-relais/', '/ecoles/700002/', '/ecoles/700003/?classe=primaire-cm2'];

async function performancePage(profil, width, nom, chemin, tour) {
  const contexte = await profil({width, height: 844}, { reducedMotion:'reduce' });
  try {
    const p = await contexte.newPage();
    const cdp = await contexte.newCDPSession(p);
    await cdp.send('Network.enable');
    await cdp.send('Network.setCacheDisabled',{cacheDisabled:true});
    await cdp.send('Network.emulateNetworkConditions',{offline:false,latency:80,downloadThroughput:400000,uploadThroughput:100000});
    await cdp.send('Emulation.setCPUThrottlingRate',{rate:3});
    await p.addInitScript(()=>{
      window.mesure={cls:0,lcp:0};
      new PerformanceObserver(l=>{for(const e of l.getEntries()) if(!e.hadRecentInput) window.mesure.cls+=e.value;}).observe({type:'layout-shift',buffered:true});
      new PerformanceObserver(l=>{window.mesure.lcp=l.getEntries().at(-1).startTime;}).observe({type:'largest-contentful-paint',buffered:true});
    });
    let octets=0;
    const erreurs=[];
    p.on('response', r=>{if(r.status()>=400)erreurs.push(r.url())});
    cdp.on('Network.loadingFinished',e=>{octets+=e.encodedDataLength;});
    const reponse=await p.goto(site+chemin);
    assert.equal(reponse.status(),200);
    assert.match(reponse.headers()['x-robots-tag'],/noindex/);
    const avant=octets;
    if(nom==='carte') {
      await p.locator('[data-fond] canvas').waitFor({timeout:20000});
      await p.locator('[data-recentrer]').waitFor({timeout:20000});
      await p.waitForLoadState('networkidle');
    }
    await p.evaluate(()=>document.fonts.ready);
    await p.waitForTimeout(300);
    await largeur(p);
    const donnees=await p.evaluate(()=>{
      const nav=performance.getEntriesByType('navigation')[0];
      const ressources=performance.getEntriesByType('resource');
      return {...window.mesure, chargement:nav.loadEventEnd, attente:nav.responseStart-nav.requestStart,
        requetes:ressources.length+1, carte:ressources.some(r=>r.name.includes('/carte/')||r.name.includes('/fond-')),
        transfert:nav.transferSize+ressources.reduce((n,r)=>n+r.transferSize,0)};
    });
    assert.equal(donnees.carte,nom==='carte');
    assert.deepEqual(erreurs,[]);
    if(tour===1) await p.screenshot({path:fichier('annuaire-'+nom+'-'+width+'.png')});
    return {tour,width,nom,avant,octets,...donnees};
  } finally {await contexte.close();}
}

async function verifier(profil) {
  for (const width of [360,390,1280,1440]) {
    const contexte=await profil({width,height:840},{javaScriptEnabled:false});
    const page=await contexte.newPage();
    const erreurs=[];
    page.on('response', r=>{if(r.status()>=400)erreurs.push(r.url());});
    for (const chemin of [...Object.values(pages),...autres]) {
      assert.equal((await page.goto(site+chemin)).status(),200,chemin);
      assert.equal(await page.locator('h1').count(),1,chemin);
      assert.equal(await page.locator('link[rel=canonical]').count(),1,chemin);
      assert.ok(await page.title());
      await largeur(page);
      if(chemin.includes('classe=primaire')) assert.match(await page.locator('.choix-recu').innerText(),/15\s000/);
      if(chemin.endsWith('700002/')) assert.equal(await page.locator('a[href^="tel:"]').count(),0);
    }
    await page.goto(site+'/');
    await page.locator('#q').fill('CM2');
    await page.keyboard.press('Enter');
    await page.locator('a.cours-public').filter({hasText:'CM2'}).first().click();
    assert.match(page.url(),/classe=primaire-cm2/);
    await page.goto(site+'/ecoles/?q=anglais+apr%C3%A8s+18h');
    await page.locator('.cours-public').first().click();
    assert.match(page.url(),/formation=anglais&groupe=conversation/);
    assert.match(await page.locator('.choix-recu').innerText(),/18 h 30/);
    assert.deepEqual(erreurs,[]);
    await contexte.close();
    console.log(width,'px, 21 pages sans script et deux sélections');
  }
  const contexte=await profil({width:390,height:844},{permissions:[]});
  const p=await contexte.newPage();
  const requetes=[];
  p.on('request',r=>requetes.push(r.url()));
  await p.goto(site+'/ecoles/?vue=carte&ecole=700001');
  await p.locator('[data-apercu] a').first().waitFor({timeout:15000});
  await p.locator('[data-gps]').click();
  await p.getByText('Position refusée',{exact:false}).waitFor();
  await contexte.grantPermissions(['geolocation']);
  await contexte.setGeolocation({latitude:-4.262118,longitude:15.262112});
  await p.locator('[data-gps]').click();
  await p.locator('[data-proches] a').first().waitFor();
  assert.match(await p.locator('[data-proches] a').first().innerText(),/Palmiers/);
  assert.ok(await p.locator('[data-zone]').isHidden());
  await p.locator('[data-oublier]').click();
  await p.locator('[data-apercu]').getByRole('link', { name: 'Voir la fiche' }).click();
  await p.locator('[data-retour]:not([hidden])').click();
  assert.match(p.url(),/ecole=700001/);
  assert.ok(!requetes.some(u=>/262118|262112/.test(u)));
  await contexte.close();
  console.log('Carte, refus puis accord GPS simulé, effacement et retour.');
}

await dansChrome(async(profil)=>{
  if(!process.argv.includes('--mesurer')) return verifier(profil);
  const mesures=[];
  const passages=process.argv.includes('--rapide')?1:5;
  for(const [nom,url] of Object.entries(pages)) {
    for(let tour=1;tour<=passages;tour++) {
      for(const width of (passages===1?[390]:[360,390,1280,1440])) {
        const mesure=await performancePage(profil,width,nom,url,tour);
        mesures.push(mesure);
        writeFileSync(fichier('mesures-annuaire.json'),JSON.stringify(mesures,null,2));
        if(tour===1)console.log(nom,width,mesure.transfert,mesure.octets,mesure.cls,mesure.lcp);
      }
    }
  }
  const depassements=mesures.filter(m=>Math.max(m.transfert,m.octets)>(m.nom==='carte'?700:200)*1024);
  assert.equal(depassements.length,0,'Dépassement du budget de transfert');
});
