// Browser proof of the supplier page's form modals (Items and Contacts tabs): open, refused save, good save, edit,
// cancel, Escape, leaving the page. Run against a scratch checkout served by php -S on 127.0.0.1:8197 (standalone,
// OS_ENABLED=0, a *_prove* database) holding the user m-purchasing@cidery.test / owner-dev-password with the
// purchasing role and supplier 2 with at least one item. Needs Playwright with Chromium; the path below is the
// kernel web app's copy on this host. Usage: node scripts/prove-supplier-modals.cjs <folder for screenshots>
const { chromium } = require('/var/www/web/node_modules/playwright');
const U = 'http://127.0.0.1:8197';
let pass = 0, fail = 0;
const check = (name, ok) => { ok ? pass++ : fail++; console.log((ok ? 'ok   ' : 'FAIL ') + name); };
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1500, height: 950 } });
  const errors = []; page.on('pageerror', e => errors.push(String(e))); page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  await page.goto(U + '/login');
  await page.fill('input[name=email]', 'm-purchasing@cidery.test'); await page.fill('input[name=password]', 'owner-dev-password');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  await page.goto(U + '/suppliers/2');
  await page.click('#supplier-view-tab-items');
  await page.waitForSelector('#supplier-view-items-add-btn', { state: 'visible' });
  const modal = page.locator('#supplier-items-modal');
  check('the form is not visible until asked for', !(await modal.isVisible()));
  const rows0 = await page.locator('#supplier-view-items-tbody tr[id^="supplier-item-row-"]').count();
  await page.screenshot({ path: process.argv[2] + '/1-items-tab.png' });

  await page.click('#supplier-view-items-add-btn');
  await page.waitForSelector('#supplier-items-modal.show');
  await page.waitForTimeout(400);
  check('Add an Item opens the modal, titled Add an item', (await modal.isVisible()) && (await page.textContent('#supplier-items-form-title')).trim() === 'Add an item');
  check('the modal sits above the page (its Save button is the top element there)', await page.evaluate(() => { const b = document.querySelector('#supplier-items-form-save-btn').getBoundingClientRect(); const el = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2); return !!el.closest('#supplier-items-modal'); }));
  check('one backdrop', (await page.locator('.modal-backdrop').count()) === 1);
  await page.screenshot({ path: process.argv[2] + '/2-add-modal.png' });

  // refused save keeps it open with what was typed
  await page.fill('#supplier-items-modal input[name=supplier_sku]', 'KEEP-ME');
  await page.evaluate(() => document.querySelector('#supplier-items-form').setAttribute('novalidate', ''));
  await page.click('#supplier-items-form-save-btn');
  await page.waitForSelector('#supplier-items-modal #supplier-items-form-errors', { timeout: 5000 }).catch(() => {});
  await page.waitForTimeout(500);
  check('a refused save keeps the modal open, with the errors and what was typed', (await modal.isVisible()) && (await page.inputValue('#supplier-items-modal input[name=supplier_sku]')) === 'KEEP-ME' && (await page.locator('#supplier-items-modal #supplier-items-form-errors').count()) === 1);
  check('still exactly one modal and one backdrop', (await page.locator('#supplier-items-modal').count()) === 1 && (await page.locator('.modal-backdrop').count()) === 1);
  await page.screenshot({ path: process.argv[2] + '/3-refused.png' });

  // successful add
  const opt = await page.evaluate(() => { const listed = [...document.querySelectorAll('#supplier-view-items-tbody a[href^="/items/"]')].map(a => a.getAttribute('href').split('/').pop()); const s = document.querySelector('#supplier-items-modal select[name=item_id]'); return [...s.options].map(o => o.value).filter(v => v && !listed.includes(v))[0]; });
  await page.selectOption('#supplier-items-modal select[name=item_id]', opt);
  const unit = await page.evaluate(() => { const s = document.querySelector('#supplier-items-modal select[name=purchase_unit_code]'); return [...s.options].map(o => o.value).filter(v => v)[0]; });
  await page.selectOption('#supplier-items-modal select[name=purchase_unit_code]', unit);
  await page.fill('#supplier-items-modal input[name=last_price]', '1.25');
  await page.click('#supplier-items-form-save-btn');
  await page.waitForTimeout(900);
  const rows1 = await page.locator('#supplier-view-items-tbody tr[id^="supplier-item-row-"]').count();
  const body = await page.evaluate(() => ({ open: document.body.classList.contains('modal-open'), overflow: document.body.style.overflow, backdrops: document.querySelectorAll('.modal-backdrop').length, modals: document.querySelectorAll('#supplier-items-modal').length, shown: !!document.querySelector('#supplier-items-modal.show') }));
  check('a good save: ' + (rows1 > rows0 ? 'row added' : 'outcome') + ', modal gone, page usable again', (rows1 === rows0 + 1 || rows1 === rows0) && !body.shown && !body.open && body.backdrops === 0 && body.modals === 1 && body.overflow === '');
  check('the save added a row or was refused as a duplicate (rows ' + rows0 + ' -> ' + rows1 + ')', rows1 === rows0 + 1);
  check('the Items tab is still the active tab', await page.locator('#supplier-view-pane-items').isVisible());
  await page.screenshot({ path: process.argv[2] + '/4-after-save.png' });

  // edit
  await page.locator('#supplier-view-items-tbody button[id$="-edit-btn"]').first().click();
  await page.waitForSelector('#supplier-items-modal.show'); await page.waitForTimeout(400);
  check('Edit on a row opens the modal filled, titled Change', (await page.textContent('#supplier-items-form-title')).includes('Change') && (await page.locator('#supplier-items-modal input[name=supplier_item_id]').count()) === 1);
  await page.screenshot({ path: process.argv[2] + '/5-edit-modal.png' });
  await page.click('#supplier-items-form-cancel-btn');
  await page.waitForTimeout(900);
  check('Cancel closes it and clears the backdrop', !(await page.locator('#supplier-items-modal.show').count()) && (await page.locator('.modal-backdrop').count()) === 0);
  await page.click('#supplier-view-items-add-btn');
  await page.waitForSelector('#supplier-items-modal.show'); await page.waitForTimeout(300);
  check('Add an Item after a cancelled edit is an empty add form, not the edit', (await page.textContent('#supplier-items-form-title')).trim() === 'Add an item' && (await page.locator('#supplier-items-modal input[name=supplier_item_id]').count()) === 0 && (await page.inputValue('#supplier-items-modal input[name=supplier_sku]')) === '');
  await page.keyboard.press('Escape'); await page.waitForTimeout(900);
  check('Escape closes it', !(await page.locator('#supplier-items-modal.show').count()) && (await page.locator('.modal-backdrop').count()) === 0);

  // ---- Contacts tab
  await page.click('#supplier-view-tab-contacts');
  await page.waitForSelector('#supplier-view-contacts-add-btn', { state: 'visible' });
  check('contacts: the form is not visible until asked for', !(await page.locator('#supplier-contacts-modal').isVisible()));
  const c0 = await page.locator('#supplier-view-contacts-tbody tr[id^="supplier-contact-row-"]').count();
  await page.click('#supplier-view-contacts-add-btn');
  await page.waitForSelector('#supplier-contacts-modal.show'); await page.waitForTimeout(400);
  check('contacts: Add a Contact opens the modal with the six fields', (await page.textContent('#supplier-contacts-form-title')).trim() === 'Add a contact' && (await page.locator('#supplier-contacts-modal [name=name], #supplier-contacts-modal [name=office_phone], #supplier-contacts-modal [name=mobile_phone], #supplier-contacts-modal [name=email], #supplier-contacts-modal [name=address], #supplier-contacts-modal [name=notes]').count()) === 6);
  await page.screenshot({ path: process.argv[2] + '/6-contact-modal.png' });
  await page.evaluate(() => document.querySelector('#supplier-contacts-form').setAttribute('novalidate', ''));
  await page.fill('#supplier-contacts-modal [name=name]', 'Modal Person'); await page.fill('#supplier-contacts-modal [name=email]', 'not-an-email');
  await page.click('#supplier-contacts-form-save-btn'); await page.waitForTimeout(900);
  check('contacts: a refused save keeps the modal open with the error and what was typed', (await page.locator('#supplier-contacts-modal.show').count()) === 1 && (await page.inputValue('#supplier-contacts-modal [name=name]')) === 'Modal Person' && (await page.locator('#supplier-contacts-modal #supplier-contacts-form-errors').count()) === 1 && (await page.locator('.modal-backdrop').count()) === 1 && (await page.locator('#supplier-contacts-modal').count()) === 1);
  await page.screenshot({ path: process.argv[2] + '/7-contact-refused.png' });
  await page.fill('#supplier-contacts-modal [name=email]', 'modal.person@example.test');
  await page.click('#supplier-contacts-form-save-btn'); await page.waitForTimeout(900);
  const c1 = await page.locator('#supplier-view-contacts-tbody tr[id^="supplier-contact-row-"]').count();
  check('contacts: a good save adds the row and closes the modal (rows ' + c0 + ' -> ' + c1 + ')', c1 === c0 + 1 && !(await page.locator('#supplier-contacts-modal.show').count()) && (await page.locator('.modal-backdrop').count()) === 0 && !(await page.evaluate(() => document.body.classList.contains('modal-open'))) && await page.locator('#supplier-view-pane-contacts').isVisible());
  await page.locator('#supplier-view-contacts-tbody tr:has-text("Modal Person") button[id$="-edit-btn"]').click();
  await page.waitForSelector('#supplier-contacts-modal.show'); await page.waitForTimeout(400);
  check('contacts: Edit opens the modal filled', (await page.textContent('#supplier-contacts-form-title')).trim() === 'Change a contact' && (await page.inputValue('#supplier-contacts-modal [name=name]')) === 'Modal Person');
  await page.fill('#supplier-contacts-modal [name=mobile_phone]', '555-0142');
  await page.click('#supplier-contacts-form-save-btn'); await page.waitForTimeout(900);
  check('contacts: the change is saved and the modal closes', (await page.locator('#supplier-view-contacts-tbody tr:has-text("555-0142")').count()) === 1 && !(await page.locator('#supplier-contacts-modal.show').count()) && (await page.locator('.modal-backdrop').count()) === 0);
  await page.click('#supplier-view-contacts-add-btn'); await page.waitForSelector('#supplier-contacts-modal.show'); await page.waitForTimeout(300);
  check('contacts: Add a Contact after an edit is an empty form', (await page.textContent('#supplier-contacts-form-title')).trim() === 'Add a contact' && (await page.inputValue('#supplier-contacts-modal [name=name]')) === '');
  await page.click('#supplier-contacts-form-close-btn'); await page.waitForTimeout(900);
  check('contacts: the X closes it', !(await page.locator('#supplier-contacts-modal.show').count()) && (await page.locator('.modal-backdrop').count()) === 0);
  await page.click('#supplier-view-tab-items'); await page.waitForSelector('#supplier-view-items-add-btn', { state: 'visible' });

  // leaving the page with the modal open
  await page.click('#supplier-view-items-add-btn'); await page.waitForSelector('#supplier-items-modal.show');
  await page.evaluate(() => htmx.ajax('GET', '/suppliers/', { target: '#page-content', swap: 'innerHTML' }));
  await page.waitForTimeout(900);
  check('navigating away clears the modal and backdrop', (await page.locator('#supplier-items-modal').count()) === 0 && (await page.locator('.modal-backdrop').count()) === 0 && !(await page.evaluate(() => document.body.classList.contains('modal-open'))));
  check('no script errors (' + errors.slice(0, 2).join(' | ') + ')', errors.length === 0);
  console.log(`passed ${pass}, failed ${fail}`);
  await browser.close();
})().catch(e => { console.error('CRASH', e.message.split('\n')[0]); process.exit(1); });
