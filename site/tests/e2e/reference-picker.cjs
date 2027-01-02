const options = '.vf-reference-window [role="option"]:not([value=""])';

async function chooseAccount(page, field, id) {
  await page.click(field);
  await (await page.waitForSelector(options + '[value="' + id + '"]')).click();
}

async function pickLeaf(page, field) {
  await page.click(field);
  const leaf = '.vf-reference-window [role="treeitem"][data-selectable="true"]:not([value=""])';
  const expand = '.vf-reference-window [aria-label="Раскрыть"]';
  await page.waitForSelector(leaf + ', ' + expand);
  while (!(await page.$(leaf))) await page.click(expand);
  await page.click(leaf);
  await page.waitForSelector('.vf-reference-window', { hidden: true });
}

module.exports = { options, chooseAccount, pickLeaf };
