/**
 * Open the page of the Landscape Lab that a tab stands for: choose the tab's area in the strip, then the tab itself
 * when the area holds several pages. Each tab names its own area, so this needs no knowledge of the grouping.
 *
 * @param {import('@playwright/test').Page} page The page that shows the sandbox.
 * @param {import('@playwright/test').Locator} tab The page's tab, shown or not.
 * @return {Promise<import('@playwright/test').Locator>} The same tab.
 */
export async function labTab(page, tab)
{
	const area = await tab.getAttribute('data-lab-in');

	await page.locator(`.terrain-sandbox [data-lab-area="${area}"]`).click();

	if(await tab.isVisible()) await tab.click();

	// A page writes its fields from the game on the frame after it shows. Wait for that frame, so a value typed at
	// once is not replaced by the game's older one.
	await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));

	return tab;
}

/**
 * Open one page of the Landscape Lab by the name its tab reads.
 *
 * @param {import('@playwright/test').Page} page The page that shows the sandbox.
 * @param {string} name The page's name as the Lab shows it, such as Weather or Sculpt.
 * @return {Promise<import('@playwright/test').Locator>} The page's tab.
 */
export function labPage(page, name)
{
	const tab = page.locator('.terrain-sandbox').getByRole('tab', {name, exact: true, includeHidden: true});

	return labTab(page, tab);
}
