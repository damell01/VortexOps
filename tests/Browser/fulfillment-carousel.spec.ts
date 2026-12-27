import { test, expect, type Page } from '@playwright/test';
test.use({actionTimeout: 10_000,navigationTimeout: 30_000,video:'off',screenshot:'only-on-failure'});
test.setTimeout(90_000);
async function login(page: Page, email: string) {
    await page.goto('/admin/login');
    await page.fill('input[type=email]',email);
    await page.fill('input[type=password]','password');
    await page.click('button[type=submit]');
    await page.waitForURL(url=>url.pathname.startsWith('/admin')&&!url.pathname.startsWith('/admin/login'));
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
    await expect(pool.getByRole('button',{name:'Take this show'})).toHaveCount(6);
    await expect(root.getByRole('button',{name:'Give',exact:true})).toHaveCount(0);
    const rail=pool.locator('[data-vxs-rail]');
    if(project==='mobile'){
        const geometry=await rail.evaluate(el=>({display:getComputedStyle(el).display,snap:getComputedStyle(el).scrollSnapType,w:el.clientWidth,sw:el.scrollWidth,pageW:document.documentElement.scrollWidth,viewport:innerWidth}));
        expect(geometry.display).toBe('flex');
        expect(geometry.snap).toContain('x');
        expect(geometry.sw).toBeGreaterThan(geometry.w);
        expect(geometry.pageW).toBeLessThanOrEqual(geometry.viewport+2);
        await rail.evaluate(el=>el.scrollTo({left:el.scrollWidth,behavior:'instant'}));
        await expect.poll(()=>rail.evaluate(el=>el.scrollLeft)).toBeGreaterThan(0);
    }else{
        await expect(rail).toHaveCSS('display','grid');
    }
    const target=card(pool,'pool A');
    await target.getByRole('button',{name:'Take this show'}).click();
    const claimed=card(taken,'pool A');
    await expect(claimed.getByRole('button',{name:'Start packing'})).toBeVisible();
    await expect(target).toHaveCount(0);
    await claimed.getByRole('button',{name:'Start packing'}).click();
    await expect(claimed.getByRole('button',{name:'Done packing'})).toBeVisible();
    page.once('dialog',dialog=>dialog.accept());
    await claimed.getByRole('button',{name:'Back to pool'}).click();
    await expect(target).toBeVisible();
    await expect(claimed).toHaveCount(0);
    await expect(target.getByText('Started, back in the pool',{exact:true})).toBeVisible();
    const manager=await browser.newContext({baseURL:'http://127.0.0.1:8000',viewport:{width:1440,height:900}});
    try{
        const p=await manager.newPage();
        await login(p,'carousel-manager@example.test');
        await expect(p.locator('.vxs').getByRole('heading',{name:'Synthetic '+project+' assigned',exact:true})).toBeVisible();
        await expect(p.locator('.vxs').getByRole('button',{name:'Give',exact:true}).first()).toBeVisible();
        await expect(p.locator('.vxs').getByRole('link',{name:'Show schedule'})).toBeVisible();
    }finally{await manager.close();}
});
