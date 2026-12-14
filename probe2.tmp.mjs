import { chromium } from 'playwright';
const browser = await chromium.launch( { executablePath: process.env.CHROME_PATH } );
const page = await browser.newPage( { viewport: { width: 1440, height: 900 } } );
await page.goto( 'http://localhost:8894/wp-login.php' );
await page.fill( '#user_login', 'admin' ); await page.fill( '#user_pass', 'password' ); await page.click( '#wp-submit' );
await page.waitForLoadState( 'networkidle' );
await page.goto( 'http://localhost:8894/wp-admin/admin.php?page=tetherpress' );
await page.waitForLoadState( 'networkidle' ); await page.waitForTimeout( 500 );
console.log( await page.evaluate( async () => {
  await document.fonts.ready;
  const loaded = [ ...document.fonts ].filter( f => f.status === 'loaded' ).map( f => f.family + ' ' + f.weight );
  const btn = [ ...document.querySelectorAll( '#tetherpress-root button' ) ].find( b => b.textContent === 'Undo' );
  const cs = getComputedStyle( btn );
  const row = btn.closest( 'li' ).getBoundingClientRect();
  return JSON.stringify( { loaded, font: cs.fontFamily, weight: cs.fontWeight, btnH: btn.getBoundingClientRect().height, rowH: row.height } );
} ) );
await browser.close();
