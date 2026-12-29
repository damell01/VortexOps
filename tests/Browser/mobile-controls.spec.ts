import { test, expect } from '@playwright/test';
import fs from 'node:fs';
test('shared mobile controls preserve bindings, keyboard access and list pages', async ({ page }) => {
    await page.setViewportSize({width:390,height:844});
    await page.setContent('<main class="fi-main"><label>Location<select id="location"><option value="">All Locations</option><option value="1">Warehouse</option><option value="2">Brandon</option><option value="3">Shelf 3</option><option value="4">Shelf 4</option><option value="5">Shelf 5</option><option value="6">Shelf 6</option><option value="7">Shelf 7</option><option value="8">Shelf 8</option><option value="9">Shelf 9</option><option value="10">Shelf 10</option></select></label><div data-vx-mobile-page>'+Array.from({length:12},(_,i)=>'<article>Item '+i+'</article>').join('')+'</div></main>');
    await page.addStyleTag({content:fs.readFileSync('resources/css/mobile-controls.css','utf8')});
    await page.evaluate(() => { (window as any).changes=0; document.querySelector('select')!.addEventListener('change',()=>{(window as any).changes++;}); });
    await page.addScriptTag({content:fs.readFileSync('resources/js/mobile-controls.js','utf8').replace(/^import .*;\n/,'')});
    await page.getByRole('button',{name:'Location: All Locations',exact:true}).click();
    const picker = page.getByRole('group', { name: 'Location', exact: true });
    await expect(picker).toBeVisible();
    await expect(picker.getByRole('button', { name: 'Warehouse', exact: true })).toBeVisible();
    await picker.getByRole('button',{name:'Brandon',exact:true}).click();
    await expect(page.locator('#location')).toHaveValue('2');
    expect(await page.evaluate(()=>(window as any).changes)).toBe(1);
    await page.getByRole('button',{name:'Location: Brandon',exact:true}).click();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('group', { name: 'Location', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button',{name:'Location: Brandon',exact:true})).toBeFocused();
    await expect(page.locator('article:visible')).toHaveCount(5);
    await page.getByRole('button',{name:'Next',exact:true}).click();
    await expect(page.locator('article:visible')).toHaveCount(5);
    await page.getByRole('button',{name:'Next',exact:true}).click();
    await expect(page.locator('article:visible')).toHaveCount(2);
    await expect(page.getByRole('button',{name:'Next',exact:true})).toBeDisabled();
    await page.setViewportSize({width:1440,height:900});
    await expect(page.locator('article:visible')).toHaveCount(12);
    await expect(page.locator('#location')).toBeVisible();
    await expect(page.locator('.vx-picker-trigger')).toBeHidden();
});

test('mobile controls recover after the panel root is replaced and then morphed', async ({ page }) => {
    await page.setViewportSize({width:390,height:844});
    await page.setContent('<div class="fi-body"><main class="fi-main"><label>Location<select id="location"><option value="1">Warehouse</option><option value="2">Shelf</option></select></label></main></div>');
    await page.addStyleTag({content:fs.readFileSync('resources/css/mobile-controls.css','utf8')});
    await page.addScriptTag({content:fs.readFileSync('resources/js/mobile-controls.js','utf8').replace(/^import .*;\n/,'')});
    const current = () => page.getByRole('button',{name:'Location: Warehouse',exact:true});
    await expect(current()).toBeVisible();

    await page.evaluate(() => {
        // Livewire navigation replaces the panel root, then emits navigated.
        document.querySelector('.fi-body')!.outerHTML = '<div class="fi-body"><main class="fi-main"><label>Location<select id="location"><option value="1">Warehouse</option><option value="2">Shelf</option></select></label></main></div>';
        document.dispatchEvent(new Event('livewire:navigated'));
    });
    await expect(current()).toBeVisible();
    await page.evaluate(() => {
        // morph-safe removes injected controls before each server morph.
        document.querySelectorAll('[data-vx-injected]').forEach(el => el.remove());
    });
    await expect(current()).toBeVisible();
    await expect(page.locator('#location')).toBeHidden();
    await current().click();
    await page.getByRole('group',{name:'Location',exact:true}).getByRole('button',{name:'Shelf',exact:true}).click();
    await expect(page.locator('#location')).toHaveValue('2');
    await expect(page.getByRole('button',{name:'Location: Shelf',exact:true})).toBeVisible();
});

test('Escape restores the mobile picker trigger after a Livewire morph replaces it', async ({page}) => {
    await page.setViewportSize({width:390,height:844});
    await page.setContent('<main class="fi-main"><div id="queue"><select aria-label="Assign worker" wire:key="worker-1"><option value="">Assign worker</option><option value="1">Packing Test</option></select></div></main>');
    await page.addStyleTag({content:fs.readFileSync('resources/css/mobile-controls.css','utf8')});
    await page.addScriptTag({content:fs.readFileSync('resources/js/mobile-controls.js','utf8').replace(/^import .*;\n/,'')});
    const current=()=>page.getByRole('button',{name:'Assign worker: Assign worker',exact:true});
    await current().click();
    await expect(page.getByRole('group',{name:'Assign worker',exact:true})).toBeVisible();
    await page.evaluate(()=>document.querySelector('.vx-picker-trigger')!.remove());
    await expect(current()).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('group',{name:'Assign worker',exact:true})).toHaveCount(0);
    await expect(current()).toBeFocused();
    await page.evaluate(()=>{
        const root=document.querySelector('#queue')!;
        document.dispatchEvent(new CustomEvent('vx:before-morph',{detail:{root}}));
        root.querySelector('.vx-picker-trigger')!.remove();
    });
    await expect(current()).toBeFocused();
});
