import { test, expect, type Page } from '@playwright/test';
test.use({actionTimeout: 10_000,navigationTimeout: 30_000,video:'off',screenshot:'only-on-failure'});
test.setTimeout(90_000);
async function waitForCleanCapture(page: Page) {
    // Wait for the real workspace entry and navigation animations to finish.
    // Do not hide overlays or notifications in CSS: the screenshot must match
    // what a signed-in worker actually sees once the page has settled.
    await expect(page.locator('[data-vx-workspace-entry]:visible')).toHaveCount(0,{timeout:15_000});
    await expect(page.locator('#vx-nav-loader.vx-show:visible')).toHaveCount(0,{timeout:15_000});
    await expect(page.locator('.fi-no-notification:visible')).toHaveCount(0,{timeout:15_000});
    await page.evaluate(async()=>{await document.fonts.ready;await new Promise<void>(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve())));});
}
async function login(page: Page, email: string) {
    await page.goto('/admin/login');
    await page.fill('input[type=email]',email);
    await page.fill('input[type=password]','password');
    await page.click('button[type=submit]');
    await page.waitForURL(url=>url.pathname.startsWith('/admin')&&!url.pathname.startsWith('/admin/login'));
    await waitForCleanCapture(page);
    await page.goto('/admin/fulfillment');
    await expect(page.locator('.vxs')).toBeVisible({timeout:30_000});
}
test('packing carousel: worker claim, start, return and manager visibility', async ({page,browser},testInfo)=>{
    const project=testInfo.project.name;
    await login(page,'carousel-'+project+'@example.test');
    const root=page.locator('.vxs');
    const taken=root.locator('[aria-labelledby=vxs-taken]');
    const pool=root.locator('[aria-labelledby=vxs-pool]');
    const card=(section: ReturnType<Page['locator']>,label:string)=>section.locator('.vxs-card').filter({has:page.getByRole('heading',{name:'Synthetic '+project+' '+label,exact:true})});
    await expect(card(taken,'assigned')).toBeVisible();
    await expect(taken.getByRole('heading',{name:'Synthetic '+(project==='desktop'?'mobile':'desktop')+' assigned',exact:true})).toHaveCount(0);
    // Mobile controls intentionally replace the visible native select with an
    // accessible trigger; the original select retains the Livewire binding.
    const picker=pool.locator('#vxs-day');
    const trigger=pool.getByRole('button',{name:/^Show date:/});
    if(project==='mobile') await expect(trigger).toBeVisible();
    else await expect(picker).toBeVisible();
    const days=await picker.locator('option').evaluateAll(options=>options.map(o=>(o as HTMLOptionElement).value));
    expect(days).toHaveLength(4);
    await expect(picker).toHaveValue(days[1]);
    await expect(pool.getByRole('button',{name:'Take this show'})).toHaveCount(1);
    await pool.getByRole('button',{name:'Next show date'}).click();
    await expect(picker).toHaveValue(days[2]);
    await pool.getByRole('button',{name:'Previous show date'}).click();
    await expect(picker).toHaveValue(days[1]);
    await pool.getByRole('button',{name:/All dates/}).click();
    await expect(picker).toHaveValue('all');
    await expect(pool.getByRole('button',{name:'Take this show'})).toHaveCount(6);
    await expect(root.getByRole('combobox',{name:'Give to a worker'})).toHaveCount(0);
    await expect(root.getByRole('button',{name:'Review & sign off'})).toHaveCount(0);
    await waitForCleanCapture(page);
    await page.evaluate(()=>window.scrollTo(0,0));
    await page.screenshot({path:testInfo.outputPath('worker-all-dates.png'),fullPage:project==='desktop',animations:'disabled'});
    const rail=pool.locator('[data-vxs-rail]');
    if(project==='mobile'){
        const geometry=await rail.evaluate(el=>({display:getComputedStyle(el).display,snap:getComputedStyle(el).scrollSnapType,w:el.clientWidth,sw:el.scrollWidth,pageW:document.documentElement.scrollWidth,viewport:innerWidth}));
        expect(geometry.display).toBe('flex');
        expect(geometry.snap).toContain('x');
        expect(geometry.sw).toBeGreaterThan(geometry.w);
        expect(geometry.pageW).toBeLessThanOrEqual(geometry.viewport+2);
        await rail.evaluate(el=>el.scrollTo({left:el.scrollWidth,behavior:'instant'}));
        await expect.poll(()=>rail.evaluate(el=>el.scrollLeft)).toBeGreaterThan(0);
        await expect(pool.locator('.vxs-dots__dot')).toHaveCount(6);
        await expect(pool.locator('.vxs-dots__dot.is-on')).toHaveCount(1);
    }else{
        await expect(rail).toHaveCSS('display','grid');
    }
    const ownDay=days[project==='desktop'?1:2];
    if(project==='mobile'){
        const label=await picker.locator('option').evaluateAll((options,day)=>options.find(o=>(o as HTMLOptionElement).value===day)?.textContent?.trim(),ownDay);
        expect(label).toBeTruthy();
        await trigger.tap();
        const mobilePicker=page.locator('.vx-compact-picker');
        await expect(mobilePicker).toBeVisible();
        await page.screenshot({path:testInfo.outputPath('mobile-date-picker.png'),animations:'disabled'});
        await mobilePicker.getByRole('button',{name:label!,exact:true}).tap();
    }else await picker.selectOption(ownDay);
    await expect(picker).toHaveValue(ownDay);
    await expect(card(taken,'assigned')).toBeVisible();
    const target=card(pool,'pool A');
    await target.getByRole('button',{name:'Take this show'}).click();
    const claimed=card(taken,'pool A');
    await expect(claimed.getByRole('button',{name:'Start packing'})).toBeVisible();
    await expect(target).toHaveCount(0);
    await expect(picker).not.toHaveValue(ownDay);
    console.log(project+': emptied date advances, own assigned show remains');
    await claimed.getByRole('button',{name:'Start packing'}).click();
    await expect(claimed.getByRole('button',{name:'Done packing'})).toBeVisible();
    await waitForCleanCapture(page);
    await claimed.scrollIntoViewIfNeeded();
    if(project==='desktop') await page.evaluate(()=>window.scrollTo(0,0));
    await page.screenshot({path:testInfo.outputPath('worker-active-packing.png'),fullPage:project==='desktop',animations:'disabled'});
    await claimed.getByRole('button',{name:'Back to pool'}).click();
    const confirm=page.getByRole('dialog',{name:'Confirm action'});
    await expect(confirm).toBeVisible();
    await confirm.getByRole('button',{name:'Confirm',exact:true}).click();
    await pool.getByRole('button',{name:/All dates/}).click();
    await expect(target).toBeVisible();
    await expect(claimed).toHaveCount(0);
    await expect(target.getByText('Started, back in the pool',{exact:true})).toBeVisible();
    const manager=await browser.newContext({baseURL:'http://127.0.0.1:8000',viewport:{width:1440,height:900}});
    try{
        const p=await manager.newPage();
        await login(p,'carousel-manager@example.test');
        await expect(p.locator('.vxs').getByRole('heading',{name:'Synthetic '+project+' assigned',exact:true})).toBeVisible();
        await expect(p.locator('.vxs').getByRole('combobox',{name:'Give to a worker'}).first()).toBeVisible();
        await expect(p.locator('.vxs').getByRole('link',{name:'Show schedule'})).toBeVisible();
        await waitForCleanCapture(p);
        await p.evaluate(()=>window.scrollTo(0,0));
        await p.screenshot({path:testInfo.outputPath('manager-packing.png'),fullPage:true,animations:'disabled'});
        const ready=p.locator('[aria-labelledby=vxs-signoff]').locator('.vxs-card').filter({has:p.getByRole('heading',{name:'Synthetic completed show',exact:true})});
        await expect(ready).toBeVisible();
        await ready.getByRole('button',{name:'Review & sign off'}).click();
        const review=p.getByRole('dialog',{name:'Synthetic completed show'});
        await expect(review).toBeVisible();
        await expect(review.getByRole('heading',{name:'Buyers & packages'})).toBeVisible();
        await expect(review.getByRole('heading',{name:'Timeline'})).toBeVisible();
        const reconciliation=review.locator('[aria-labelledby=vxf-so-rec]');
        await expect(reconciliation.getByText('Verify source data',{exact:true})).toBeVisible();
        await expect(reconciliation.getByText('No imported orders or shipments are available for this show.',{exact:false})).toBeVisible();
        await expect(reconciliation.getByText('All accounted for',{exact:true})).toHaveCount(0);
        await expect(reconciliation.getByText('Imported records matched',{exact:true})).toHaveCount(0);
        await expect(review.getByRole('button',{name:'Sign off show',exact:true})).toBeEnabled();
        await waitForCleanCapture(p);
        await p.screenshot({path:testInfo.outputPath('manager-signoff-review.png'),animations:'disabled'});
        await review.getByRole('button',{name:'Close',exact:true}).click();
        await expect(review).toHaveCount(0);
        // Review only: the completed show is still awaiting manager sign-off.
        await expect(ready).toBeVisible();
    }finally{await manager.close();}
});
