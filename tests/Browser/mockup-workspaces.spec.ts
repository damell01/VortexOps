import { test, expect } from '@playwright/test';
import fs from 'node:fs';
async function login(page, email: string) {
 const state='storage/mockup-auth-'+email.replace(/[^a-z0-9]/gi,'_')+'.json';
 if(fs.existsSync(state)){
  await page.context().addCookies(JSON.parse(fs.readFileSync(state,'utf8')).cookies);
  await page.goto('/admin');
  return;
 }
 await page.goto('/admin/login');
 await page.locator('input[type=email]').fill(email);
 await page.locator('input[type=password]').fill('MockupTest123!');
 await page.getByRole('button', {name:'Sign in', exact:true}).click();
 await expect(page.locator('input[type=password]')).toHaveCount(0,{timeout:20000});
 await page.context().storageState({path:state});
}
for (const width of [390, 1280, 1920]) {
 test(`streamer home and report tabs at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:1000});
  await login(page,'mockup-streamer@example.test');
  await expect(page.locator('[data-vx-page=streamer-home]')).toBeVisible();
  await page.getByRole('navigation',{name:'Report views'}).getByRole('button',{name:/All shows/}).click();
  const savedReport=page.locator('.vsh-card').filter({hasText:'Items logged 1'});
  await expect(savedReport).toHaveCount(1);
  await expect(savedReport).toContainText('Continue report');
  await page.getByRole('navigation',{name:'Report views'}).getByRole('button',{name:/Upcoming/}).click();
  await expect(page.locator('.vsh-card').filter({hasText:'Friday Claims w/ Brandon'})).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+2)).toBe(true);
  await page.screenshot({path:`tests/Browser/output/streamer-home-${width}.png`,fullPage:true});
 });
 test(`assistant dashboard and private paid history at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:1000});
  await login(page,'mockup-assistant@example.test');
  await expect(page.locator('[data-vx-page=assistant-dashboard]')).toBeVisible();
  await expect(page.getByRole('button',{name:'Clock in',exact:true})).toBeVisible();
  await expect(page.getByRole('heading',{name:'Paid pay runs',exact:true})).toBeVisible();
  await expect(page.getByRole('heading',{name:'Upcoming shows',exact:true})).toHaveCount(0);
  await expect(page.getByRole('heading',{name:'Recent shows',exact:true})).toHaveCount(0);
  await expect(page.getByText('Top Net Shows',{exact:false})).toHaveCount(0);
  await expect(page.getByText('$125.25',{exact:false}).first()).toBeVisible();
  await expect(page.getByText('$9,999.22',{exact:false})).toHaveCount(0);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+2)).toBe(true);
  await page.screenshot({path:`tests/Browser/output/assistant-dashboard-${width}.png`,fullPage:true});

 });
 test(`header and centered show modal at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:1000});
  await login(page,fs.readFileSync('storage/mockup-owner.txt','utf8').trim());
  await page.goto('/admin/shows-overview');
  await expect(page.locator('.fi-main')).toBeVisible();
  if(width>=1024){
   const search=page.locator('.fi-global-search-field');
   if(await search.count()){
    const overlap=await search.evaluate(el=>{
     const a=el.getBoundingClientRect();
     return [...document.querySelectorAll('.vx-mega-channel')].some(c=>{const b=c.getBoundingClientRect();return a.left<b.right && a.right>b.left && a.top<b.bottom && a.bottom>b.top;});
    });
    expect(overlap).toBe(false);
   }
  }
  await page.getByRole('group',{name:'Calendar view'}).getByRole('button',{name:'Cards',exact:true}).click();
  await page.getByRole('button',{name:'Today',exact:true}).click();
  const show=page.locator('[data-vx-shows-results]').getByRole('button').filter({hasText:'Claims w/ Brandon'}).first();
  await show.click();
  const modal=page.locator('.vx-drawer');
  await expect(modal).toBeVisible();
  const box=await modal.boundingBox();
  expect(Math.abs(box!.x+box!.width/2-width/2)).toBeLessThan(3);
  expect(box!.width).toBeLessThan(width);
  if(width>=1024)expect(box!.width).toBeGreaterThan(850);
  await page.screenshot({path:`tests/Browser/output/show-modal-${width}.png`});
  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
 });
}

for (const width of [390, 1280, 1920]) {
 test(`packing worker workspace at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:1000});
  await login(page,'mockup-packer@example.test');
  const workspace=page.locator('[data-vx-page=fulfillment-worker]');
  await expect(workspace).toBeVisible();
  await expect(workspace.getByRole('heading',{name:'My Packing Workspace'})).toBeVisible();
  await expect(workspace.getByRole('link',{name:'My packing report'})).toBeVisible();
  await expect(workspace.getByRole('button',{name:'Find a package',exact:true})).toHaveCount(0);
  await expect(workspace.locator('#vxf-findpkg-input')).toHaveCount(0);
  await expect(workspace.getByRole('link',{name:'Resume packing'})).toBeVisible();
  await expect(workspace.getByRole('table',{name:'My assigned shows'})).toContainText('Assigned packing fixture');
  await expect(workspace.getByRole('table',{name:'Upcoming assignments'})).toContainText('Upcoming packing fixture');
  await expect(workspace.getByRole('button',{name:/^Today ·/})).toHaveAttribute('aria-pressed','true');
  await expect(workspace.getByText('Pool packing fixture',{exact:true})).toHaveCount(0);
  await workspace.getByRole('button',{name:'All dates',exact:true}).click();
  const pool=workspace.getByRole('region',{name:'Open packing pool shows'});
  await expect(pool).toContainText('Pool packing fixture');
  await expect(workspace.getByText('Other worker private fixture')).toHaveCount(0);
  await expect(workspace.locator('.pk-slider')).toHaveCount(0);
  await expect(workspace.locator('table.vx-mobile-report-table')).toHaveCount(0);
  await expect(page.locator('.fi-topbar-database-notifications-btn')).toBeVisible();
  if(width===390){
   const action=pool.getByRole('listitem').filter({hasText:'Pool packing fixture'}).getByRole('button',{name:'Claim show'});
   const box=await action.boundingBox();
   expect(box!.x+box!.width).toBeLessThanOrEqual(width+1);
   const rail=pool.locator('.pk-pool-rail');
   await expect(pool.getByRole('button',{name:'Next pool shows'})).toBeEnabled();
   await pool.getByRole('button',{name:'Next pool shows'}).click();
   await expect.poll(()=>rail.evaluate(el=>el.scrollLeft)).toBeGreaterThan(0);
   await pool.getByRole('button',{name:'Previous pool shows'}).click();
   await expect.poll(()=>rail.evaluate(el=>el.scrollLeft)).toBeLessThan(3);
  }
  await expect(workspace.getByRole('columnheader',{name:'Alerts'})).toHaveCount(0);
  await expect(pool.getByRole('listitem')).toHaveCount(9);
  if(width>=768){
   await expect(pool.getByRole('button',{name:'Next pool shows'})).toBeHidden();
   const rail=pool.locator('.pk-pool-rail');
   expect(await rail.evaluate(el=>getComputedStyle(el).gridAutoFlow)).toBe('row');
   const cards=pool.getByRole('listitem');
   const first=await cards.first().boundingBox(), last=await cards.last().boundingBox();
   expect(last!.y).toBeGreaterThan(first!.y);
   expect(await rail.evaluate(el=>el.scrollWidth<=el.clientWidth+2)).toBe(true);
  }
  await expect(workspace.getByRole('button',{name:'All dates',exact:true})).toHaveAttribute('aria-pressed','true');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2)).toBe(true);
  await page.screenshot({path:`tests/Browser/output/packing-worker-${width}.png`,fullPage:true});
  if(width===1280){
   const row=pool.getByRole('listitem').filter({hasText:'Pool packing fixture'});
   await row.getByRole('button',{name:'Claim show'}).click();
   const assigned=workspace.getByRole('table',{name:'My assigned shows'}).getByRole('row').filter({hasText:'Pool packing fixture'});
   await expect(assigned).toBeVisible();
   await expect(assigned.getByRole('button',{name:'Start packing'})).toBeVisible();
   await expect(pool.getByText('Pool packing fixture')).toHaveCount(0);
   await assigned.getByRole('button',{name:'Back to pool'}).click();
   const confirm=page.getByRole('dialog',{name:'Confirm action'});
   await expect(confirm).toBeVisible();
   await confirm.getByRole('button',{name:'Confirm',exact:true}).click();
   await expect(pool.getByText('Pool packing fixture')).toBeVisible();
  }
 });
}

for (const width of [390, 1440]) {
 test(`Shows Overview daily results and persistent controls at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:900});
  await login(page,fs.readFileSync('storage/mockup-owner.txt','utf8').trim());
  await page.goto('/admin/shows-overview');
  const controls=page.locator('[data-vx-shows-controls]');
  const results=page.locator('[data-vx-shows-results]');
  const views=controls.getByRole('group',{name:'Calendar view'});
  await views.getByRole('button',{name:'Cards',exact:true}).click();
  await controls.getByRole('button',{name:'Today',exact:true}).click();
  await expect(results.locator('.vx-scard')).toHaveCount(19);
  await expect(results.getByText('Overview selected other day')).toHaveCount(0);
  const totals=await controls.locator('.vx-kstrip .vx-kcell .v').allTextContents();
  if(width===1440)expect(await results.locator('.vx-cards-grid').evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length)).toBe(4);
  const top=(await controls.boundingBox())!.y;
  await results.evaluate(el=>el.scrollTop=el.scrollHeight);
  expect(await results.evaluate(el=>el.scrollTop)).toBeGreaterThan(0);
  expect(Math.abs((await controls.boundingBox())!.y-top)).toBeLessThan(2);
  await expect(controls.getByRole('searchbox',{name:'Search shows'})).toBeVisible();
  await controls.getByRole('button',{name:'Sync details',exact:true}).click();
  await expect(page.getByRole('dialog',{name:'Whatnot live sync'})).toBeVisible();
  await page.getByRole('button',{name:'Close sync progress'}).click();
  await expect(page.getByRole('dialog',{name:'Whatnot live sync'})).toBeHidden();
  await views.getByRole('button',{name:'List',exact:true}).click();
  await expect(results.getByRole('row')).toHaveCount(20);
  await expect(results.getByRole('button',{name:'View Overview row 18'})).toBeVisible();
  const selected=fs.readFileSync('storage/mockup-overview-date.txt','utf8').trim();
  await controls.getByLabel('Jump to show date').fill(selected);
  await expect(results.getByText('Overview selected other day')).toBeVisible();
  await expect(results.getByText('Overview row 18')).toHaveCount(0);
  await expect(controls.locator('.vx-kstrip .vx-kcell .v')).toHaveText(totals);
  await results.getByRole('button',{name:'View Overview selected other day'}).click();
  await expect(page.locator('.vx-drawer')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('.vx-drawer')).toBeHidden();
  await page.goto('/admin/shows-overview');
  await expect(views.getByRole('button',{name:'List',exact:true})).toHaveAttribute('aria-pressed','true');
  await expect(results.getByText('Overview row 18')).toBeVisible();
  await controls.getByRole('searchbox',{name:'Search shows'}).fill('Overview row 18');
  await expect(results.getByRole('row')).toHaveCount(2);
  await page.goto('/admin/shows-overview');
  await expect(controls.getByRole('searchbox',{name:'Search shows'})).toHaveValue('Overview row 18');
  await controls.getByRole('searchbox',{name:'Search shows'}).fill('');
  await expect(results.getByRole('row')).toHaveCount(20);
  await views.getByRole('button',{name:'Cards',exact:true}).click();
  await expect(results.locator('.vx-scard')).toHaveCount(19);
  await controls.getByRole('button',{name:'Next',exact:true}).click();
  await expect(results.getByText('No shows on')).toBeVisible();
  await controls.getByRole('button',{name:'Today',exact:true}).click();
  await expect(results.locator('.vx-scard')).toHaveCount(19);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2)).toBe(true);
  await page.screenshot({path:`tests/Browser/output/shows-overview-${width}.png`});
 });
}

for (const width of [390, 1440]) {
 test(`fulfillment manager styled assignment and sign-off at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:900});
  await login(page,fs.readFileSync('storage/mockup-owner.txt','utf8').trim());
  await page.goto('/admin/fulfillment');
  const workspace=page.locator('.pk-work');
  const findPackage=workspace.getByRole('button',{name:'Find a package',exact:true});
  await expect(findPackage).toBeVisible();
  await findPackage.click();
  await expect(workspace.locator('#vxf-findpkg-input')).toBeVisible();
  await findPackage.click();
  await expect(workspace.locator('#vxf-findpkg-input')).toBeHidden();
  const review=workspace.getByRole('button',{name:/Review sign-offs/});
  await expect(review).toBeVisible();
  await review.click();
  const queue=workspace.getByRole('region',{name:'Completed shows awaiting review'});
  await expect(queue).toBeVisible();
  if(width===390){
   const row=queue.locator('.pk-signoff-row').filter({hasText:'Finished sign-off fixture'});
   await row.getByRole('button',{name:'Review & sign off'}).click();
   const dialog=page.getByRole('dialog',{name:'Finished sign-off fixture'});
   await expect(dialog).toBeVisible();
   await dialog.getByRole('button',{name:'Sign off show',exact:true}).click();
   await expect(dialog.getByText(/Signed off by/)).toBeVisible();
   await dialog.getByRole('button',{name:'Done',exact:true}).click();
   await expect(review).toContainText('0');
  } else {
   await expect(queue.getByText('No finished shows are waiting for sign-off.')).toBeVisible();
  }
  await workspace.getByRole('navigation',{name:'Show queue'}).getByRole('button',{name:'Open pool',exact:true}).click();
  const date=workspace.locator('[aria-label="Show date"]');
  const dateTrigger=width===390?workspace.getByRole('button',{name:/^Show date:/}):date;
  await dateTrigger.click();
  const datePicker=page.getByRole('group',{name:'Show date',exact:true});
  const dateDialog=page.getByRole('dialog',{name:'Show date',exact:true});
  const dateMenu=datePicker.or(dateDialog);
  await expect(dateMenu).toBeVisible();
  await dateMenu.getByRole('button',{name:/All dates/}).click();
  await workspace.getByRole('searchbox',{name:'Search open shows or streamers'}).fill('Pool packing fixture');
  const pool=workspace.locator('#packing-open');
  const row=pool.getByRole('row').filter({hasText:'Pool packing fixture'});
  await expect(row).toBeVisible();
  const label='Give to a worker · Pool packing fixture';
  const trigger=width===390?row.getByRole('button',{name:label+': Assign worker',exact:true}):row.getByRole('combobox',{name:label,exact:true});
  await trigger.click();
  const menu=page.getByRole('group',{name:label,exact:true});
  await expect(menu).toBeVisible();
  const rect=await menu.boundingBox();
  expect(rect!.x).toBeGreaterThanOrEqual(0);
  expect(rect!.x+rect!.width).toBeLessThanOrEqual(width+1);
  await page.keyboard.press('Escape');
  await expect(menu).toHaveCount(0);
  await expect(trigger).toBeFocused();
  await trigger.click();
  await menu.getByRole('button',{name:'Packing Test',exact:true}).click();
  await workspace.getByRole('navigation',{name:'Show queue'}).getByRole('button',{name:'Assigned',exact:true}).click();
  const assigned=workspace.locator('#packing-assigned').getByRole('row').filter({hasText:'Pool packing fixture'});
  await expect(assigned).toBeVisible();
  const assignedTrigger=width===390?assigned.getByRole('button',{name:label+': Packing Test',exact:true}):assigned.getByRole('combobox',{name:label,exact:true});
  await assignedTrigger.click();
  await menu.getByRole('button',{name:'Return to pool',exact:true}).click();
  await workspace.getByRole('navigation',{name:'Show queue'}).getByRole('button',{name:'Open pool',exact:true}).click();
  await expect(row).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2)).toBe(true);
 });
}

test('desktop navigation keeps both context pickers and every link inside the header', async ({page}) => {
 await login(page, fs.readFileSync('storage/mockup-owner.txt','utf8').trim());
 await page.goto('/admin/weekly-payout-batches');
 const nav = page.locator('.vx-desktop-mega-nav');
 await expect(nav).toBeVisible();
 for (const width of [1024, 1280, 1400, 1920]) {
  await page.setViewportSize({width, height: 900});
  await expect(nav.locator('.vx-picker-btn')).toHaveCount(2);
  const fits = await nav.evaluate(el => {
   const bar = el.closest('.fi-topbar')!;
   const bounds = bar.getBoundingClientRect();
   const boxes = [...bar.querySelectorAll('.vx-mega-brand, .vx-nav-context .vx-picker-btn, .vx-mega-home, .vx-mega-trigger, .fi-topbar-end')]
    .map(item => item.getBoundingClientRect()).filter(box => box.width > 0);
   return boxes.every((a, i) => a.left >= 0 && a.right <= innerWidth && a.bottom <= bounds.bottom &&
    boxes.slice(i + 1).every(b => a.right <= b.left || a.left >= b.right || a.bottom <= b.top || a.top >= b.bottom));
  });
  expect(fits, 'Header at '+width+'px').toBe(true);
 }
});

for (const width of [390, 1440]) {
 test(`fulfillment worker onboarding modal at ${width}`, async ({page}) => {
  await page.setViewportSize({width,height:900});
  await login(page,'mockup-fulfillment-admin@example.test');
  await page.goto('/admin/fulfillment');
  const workspace=page.locator('.pk-work');
  await workspace.getByRole('button',{name:'Add fulfillment worker',exact:true}).click();
  const dialog=page.getByRole('dialog').filter({has:page.getByRole('heading',{name:'Add a fulfillment worker',exact:true})});
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('textbox',{name:/^Name\*?$/})).toBeVisible();
  await expect(dialog.getByRole('textbox',{name:/^Email\*?$/})).toBeVisible();
  await expect(dialog.getByLabel('Temporary password (optional)',{exact:true})).toBeVisible();
  await expect(dialog.getByLabel('Roles',{exact:true})).toHaveCount(0);
  await expect(dialog.getByRole('button',{name:'Create worker',exact:true})).toBeVisible();
  if(width===1440){
   await dialog.getByRole('textbox',{name:/^Name\*?$/}).fill('Browser Worker Fixture');
   await dialog.getByRole('textbox',{name:/^Email\*?$/}).fill('browser-worker-created@example.test');
   await dialog.getByLabel('Temporary password (optional)',{exact:true}).fill('TemporaryFixture123!');
   const invite=dialog.getByRole('switch',{name:'Email them an invitation'});
   await expect(invite).toHaveAttribute('aria-checked','true');
   await invite.click();
   await expect(invite).toHaveAttribute('aria-checked','false');
   await dialog.getByRole('button',{name:'Create worker',exact:true}).click();
   await expect(page.getByText('Fulfillment worker created',{exact:true})).toBeVisible();
  } else {
   await dialog.getByRole('button',{name:'Cancel',exact:true}).click();
  }
  await expect(dialog).toBeHidden();
 });
}
