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

	return tab;
}

/**
 * Open one page of the Landscape Lab by the name its tab reads.
 *
 * @param {import('@playwright/test').Page} page The page that shows the sandbox.
 * @param {string} name The page's name, such as Weather.
 * @return {Promise<import('@playwright/test').Locator>} The page's tab.
 */
export function labPage(page, name)
{
	return labTab(page, page.locator(`.terrain-sandbox [role="tab"][data-tab="${name.toLowerCase()}"]`));
}
