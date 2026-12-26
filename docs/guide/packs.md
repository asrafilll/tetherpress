# Plugin packs

A plugin pack lets your AI app work with one popular plugin, such as Yoast SEO or WooCommerce.

A pack turns on by itself when its plugin is active. You don't need to set anything up.

## Which packs there are

- **Yoast SEO:** read and change the SEO title, meta description, focus keyphrase, canonical URL, "hide from search engines", social previews and primary category of a page. The app can also read the SEO and readability scores, and change the title separator for the whole site.
- **Rank Math SEO:** the same kind of fields for Rank Math, plus its SEO score.
- **Slim SEO:** title, description, "hide from search engines" and canonical URL.
- **Polylang:** see your languages, set the language of a page, link pages that are translations of each other, and start a translation. A new translation is a draft copy in the original language, ready for the app to translate.
- **WooCommerce:** list, create and edit simple products (name, prices, sale price, SKU, stock, status, descriptions, categories and images). Read orders, change an order's status and add order notes.
- **Advanced Custom Fields (ACF):** see which custom fields a page has, read their values and change them. CordWP checks each value first, for example that a number field gets a number.
- **Kadence Blocks:** find Kadence blocks on a page, read their settings and change them. The rest of the page stays exactly as it was.

## Undo works here too

Every change a pack makes is saved in the history first, like any other change. You can undo it from **CordWP → Activity**, or ask the app to undo it. Emails a plugin sends (WooCommerce order emails, for example) cannot be taken back.

If someone changed the same thing after the app did, CordWP asks before it undoes anything.

Some things can't be taken back:

- **WooCommerce emails.** Changing an order's status can send the customer an email. A customer note always emails the customer. Undo puts the status back, but the email is already sent.
- **Repeater and flexible content fields in ACF.** The app can read them, but it can't change them yet. Change those in wp-admin.

## Customer details in orders

Orders never include payment details.

People who can manage WooCommerce see the customer's email and phone number. Other roles see them partly hidden, like `j***@e***.com`.

## Turning a pack off

Go to **CordWP → Settings → Plugin support** and switch the pack off. The app then can't use any of that pack's abilities. Your plugin keeps working as normal.

You can also turn off a single ability, as with any other ability. See [Turning things off](turning-things-off.md).

## When a pack doesn't show up

- Check that the plugin is active under **Plugins**.
- Polylang: add at least one language in Polylang first.
- Very old or very new plugin versions may lack something a pack needs. The app then gets a clear message instead of an error on your site. Please [report it](https://github.com/asrafilll/tetherpress/issues), with the plugin version.

Tested with Yoast SEO 28.7, Rank Math 1.0.284, Slim SEO 4.11.8, Polylang 3.9.3, WooCommerce 11.0.2, ACF 6.8.13 and Kadence Blocks 3.9.3, on WordPress 6.9.
