/**
 * The expected texts in tests/fixtures/html-samples.json are what Chromium shows. HtmlTextTest compares
 * HtmlText with the same file. Usage: node tests/html_text_browser_check.cjs
 */
const { chromium } = require('playwright');
const samples = require('./fixtures/html-samples.json');

(async () => {
	const browser = await chromium.launch();
	const page = await browser.newPage();
	let failed = 0;
	let html = '';
	await page.route('**/*', (route) => route.request().url() === 'http://sample.test/' ? route.fulfill({ contentType: 'text/html; charset=utf-8', body: html }) : route.abort());
	for (const sample of samples) {
		html = sample.html;
		await page.goto('http://sample.test/', { waitUntil: 'domcontentloaded' });
		const shown = await page.evaluate(() => {
			for (const field of document.querySelectorAll('textarea')) {
				const div = document.createElement('div'); // innerText leaves out what is in a field.
				div.textContent = field.value;
				field.replaceWith(div);
			}
			return document.body.innerText;
		});
		const text = shown.replace(/\s+/g, ' ').trim();
		const ok = text === sample.text;
		failed += ok ? 0 : 1;
		console.log(`${ok ? 'PASS' : 'FAIL'} ${sample.name}${ok ? '' : `: ${JSON.stringify(text)} instead of ${JSON.stringify(sample.text)}`}`);
	}
	await browser.close();
	process.exit(failed ? 1 : 0);
})();
