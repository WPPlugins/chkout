=== Chkout ===
Contributors: chkout
Tags: personalisation, analytics, woocommerce, ecommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress or WooCommerce to Chkout with one plugin. No tag snippet to copy and paste.

== Description ==

Chkout connects a WordPress or WooCommerce site to the Chkout conversion and personalisation platform.

After an administrator presses **Connect to Chkout** and chooses a channel, the plugin installs Chkout's asynchronous tag on public storefront pages. On WooCommerce stores it also supplies product, cart, checkout and verified purchase context, and associates Chkout visitor identifiers with orders.

When landing pages are enabled for the linked channel in Chkout, the plugin also serves those pages at `/chkout/<page>` on this site's address. These pages are fetched by the WordPress server from Chkout and displayed instead of the WordPress theme. The site must use pretty permalinks (choose a structure other than **Plain** in **Settings → Permalinks**).

Landing-page HTML is filtered locally. Some inline presentation styles, including transforms and transitions, can be removed by WordPress's safe-style policy; use the page stylesheet for those styles.

The plugin does not make storefront requests to Chkout until an administrator completes Connect or saves a channel ID manually. It does not load the tag in WordPress administration, REST, AJAX, cron, feed, login or preview requests.

Learn more at [chkout.ai](https://chkout.ai/).

== Installation ==

1. Install and activate Chkout from the WordPress Plugins screen.
2. Open **Settings → Chkout**.
3. Press **Connect to Chkout** and choose the Studio channel for this site. Fresh hosted installations connect to Production.
4. Return to WordPress and confirm the connected status.

If your host allows only one concurrent PHP worker, the one-click callback cannot complete. Expand **Advanced** and save the channel ID supplied by Chkout instead.

== Frequently Asked Questions ==

= Does this plugin require WooCommerce? =

No. The Chkout tag works on WordPress sites. WooCommerce adds commerce page context, funnel events and order attribution when it is active.

= How do I use Dev or Staging for testing? =

Production is the default, and developer environment controls are hidden on production sites. A developer can enable them by adding `define( 'CHKOUT_ALLOW_ENVIRONMENT_SWITCHING', true );` to `wp-config.php` before WordPress loads. Then expand **Developer settings** in **Settings → Chkout**, choose the environment and press **Save environment** before connecting.

Changing environment clears the local connection and pending handshakes, and attempts to disconnect from the previous service. Connect again to a channel in the selected environment. If the previous service is unreachable, disconnect its site entry in that environment's Studio separately. Saving the same environment preserves the connection. Existing CHKOUT_ENV configuration is used until you save a selection; the saved selection then takes precedence.

The corresponding Chkout services and WordPress connection feature must already be available in the selected environment. Clear storefront page caches after changing environment.

= Will Chkout block page rendering? =

On ordinary WordPress and WooCommerce pages, the tag loads asynchronously and the plugin does not make a server-side Chkout request to render the page.

Chkout landing pages at `/chkout/<page>` are different: when this feature is enabled, WordPress fetches the complete page from Chkout before returning it to the visitor. This request can take up to five seconds. Eligible public pages may be cached locally for up to 60 seconds; preview pages, pages carrying module descriptors and requests with query parameters are not cached. If Chkout cannot return the page, WordPress handles the request normally, usually showing its own 404 page.

= What happens if my site is cloned or moved? =

The plugin compares the current site address with the address linked in Chkout. A copied or moved site does not print the live tag until an administrator reconnects it.

= What is removed when I uninstall the plugin? =

The plugin removes its settings, connection secret, cached connection state and transients. It keeps Chkout visitor metadata already attached to WooCommerce orders so historical order records are not silently altered.

= Can Chkout change my site's content? =

Only after an administrator selects **Allow Chkout to edit content** in Settings → Chkout. Chkout can then create draft pages and posts, and update the title, content, excerpt, slug, status and SEO title and description of pages and posts and the name, slug and descriptions of WooCommerce products and product categories, each time a person approves the change in Chkout. Edits are made as that administrator, so WordPress records them in revisions as usual. Chkout never deletes content: undoing a page or post it created moves it to the bin. Turn it off from the same screen at any time; disconnecting the site also turns it off.

= Can I disconnect the site? =

Yes. Disconnect it from the WordPress settings screen or the WordPress integration card in Chkout Studio.

== External services ==

This plugin connects to Chkout services only after an administrator completes Connect or manually saves a Chkout channel ID.

* `edge.chkout.app` handles the one-time Connect exchange, signed connection-status checks, registration of this site's landing page public key and disconnect requests. During Connect the plugin sends the site's home URL, WordPress site URL, REST URL, plugin version and a short-lived random state. Linked sites send a link identifier, timestamp and request signature for status or disconnect operations.
* Chkout's servers call this site's `/wp-json/chkout/v1/content` endpoint only after an administrator allows content editing. Each request is signed with this site's connection secret, carries a timestamp and a single-use nonce, and reads or changes one page, post, product or product category that a person approved in Chkout. The response returns that item's editable fields.
* `cdn.chkout.app` answers this site's server when a visitor opens a Chkout landing page here (`/chkout/<page>`). The request carries the page's address, the visitor's query string as it appears in the link they opened (for example campaign parameters, or anything else the link includes), a timestamp, this site's public key and a signature. No cookies, visitor IP address or other request headers are forwarded in this server request.
* `cdn.chkout.app` serves the asynchronous Chkout tag to storefront browsers. The request can include the linked channel, current page path and type, product reference, and first-party Chkout visitor, session and personalisation identifiers when present. On WooCommerce stores the browser tag can read the product, cart, checkout, add-to-cart and verified-order context printed by this plugin.
* On Chkout landing pages, the visitor's browser also loads Chkout's `components.js` from a content-addressed `cdn.chkout.app/lib/pages/<hash>/components.js` URL with a matching Subresource Integrity hash. It provides form handling, consent controls and the page's built-in components. The tag follows the channel's consent configuration; preview and withheld-consent pages do not load the tag. Direct browser requests expose the visitor's IP address and ordinary browser request information to the destination service.
* Chkout landing pages can run page modules: interactive scripts and styles the merchant approves in Chkout before they are published. The visitor's browser loads them, with the Chkout runtime and any pinned library they use, from `cdn.chkout.app` at content-addressed URLs for the linked channel (`/x/<linked-channel>/<hash>/<generation>.js|css`, `/lib/xrt/` and `/lib/vendor/<name>/<version>/<hash>.js`), each with a SHA-256 Subresource Integrity hash that the SRI-pinned `components.js` checks before running it. The plugin keeps the page's module list only when every address is on the selected CDN for the linked channel, and only under the security policy Chkout sends for the page, which is added to any policy the site already sets. Modules are off until an administrator confirms, under Settings → Chkout → Advanced, that nothing but this WordPress site is served on its domain, because modules share the address's browser storage. Then this site's signed page request says it supports them (`page-modules/1`); sites that share their address with other sites or applications (a subdirectory multisite, or WordPress installed under a path) do not, and their pages are served without modules. Chkout can turn modules off for a channel without unpublishing the page. Module-bearing pages are not cached locally or in the visitor's browser.
* When a visitor submits a Chkout landing-page form, the browser POSTs their entered field values, consent response when configured, page/form/revision identifiers, page URL and campaign parameters, and available Chkout visitor/session identifiers to `edge.chkout.app/v1/public/forms/<id>/submissions`. Existing HubSpot/Meta attribution cookie values are included only where the page's consent state permits them. A configured bot-protection token is included. Chkout uses this information to validate and store the submission and attribute it to the page.

Landing pages can also use the following external services, depending on the merchant's published page and channel configuration:

* **Cloudflare Turnstile**, only when the merchant selects it for form bot protection. The browser loads its challenge script from `challenges.cloudflare.com` using the merchant's site key. Cloudflare processes the visitor's IP address, browser/device signals, site origin and challenge information to distinguish people from bots. The resulting token is sent to Chkout with the form submission for verification. See the [Cloudflare terms](https://www.cloudflare.com/terms/), [privacy policy](https://www.cloudflare.com/privacypolicy/) and [Turnstile privacy addendum](https://www.cloudflare.com/turnstile-privacy-policy/).
* **Google reCAPTCHA v2**, only when the merchant selects it for form bot protection. The browser loads Google's challenge script, frames and related resources from `www.google.com/recaptcha/`, `recaptcha.google.com/recaptcha/` and `www.gstatic.com/recaptcha/` using the merchant's site key. Google receives the visitor's IP address, browser and challenge information and may use cookies for the check. The resulting token is sent to Chkout with the form submission for verification. See the [Google terms](https://policies.google.com/terms), [privacy policy](https://policies.google.com/privacy) and [reCAPTCHA service terms](https://cloud.google.com/terms/service-terms).
* **Page asset hosts** chosen by the merchant. Images, fonts and videos referenced by a published page are requested directly by the visitor's browser from Chkout's CDN or the page's configured asset hosts. Those hosts receive the visitor's IP address and normal browser request information. The exact hosts depend on the page; the merchant should identify their chosen providers and applicable terms/privacy policies in their site's notices.

When Dev or Staging is selected, the matching services use `edge-dev.chkout.dev` / `cdn-dev.chkout.dev` or `edge-staging.chkout.dev` / `cdn-staging.chkout.dev`. Connect opens `studio-dev.chkout.dev` or `studio-staging.chkout.dev` respectively; Production opens `studio.chkout.app`.

Chkout processes this information to provide merchant-authorised analytics, experiments and personalisation. Chkout does not receive storefront data from this plugin before Connect or a manually saved channel ID.

Use of Chkout services is subject to the [Chkout terms](https://chkout.ai/terms/) and [privacy policy](https://chkout.ai/privacy/). Other providers' terms and privacy notices are linked above.

== Changelog ==

= 0.7.1 =
* Updates now come from WordPress.org. A site that installed Chkout from its download link moves across with this update and keeps its connection and settings.

= 0.7.0 =
* Fast mode is now a switch on Settings → Chkout. With it on, Chkout loads before your pages first appear, so visitors see your experiences without a flicker; each page waits for Chkout to load. A site that was loading Chkout in fast mode keeps it after the update, and the plugin no longer checks Chkout for it.

= 0.6.0 =
* Landing pages can run their page modules on this site, as they do on the page's Chkout address: interactive scripts and styles approved in Chkout, loaded from Chkout's CDN with Subresource Integrity. An administrator turns this on under Settings → Chkout → Advanced by confirming that nothing else is served on the site's domain.
* A landing page's components keep the linked channel, so review elements on the page read its reviews.

= 0.5.0 =
* An administrator can allow Chkout to edit content from Settings → Chkout. Chkout can then create draft pages and posts and update page, post, WooCommerce product and product category copy, and SEO titles and descriptions where Yoast SEO 29 or later is active, when you approve a change in Chkout. Each edit is made as that administrator and can be undone. Chkout only moves content it created to the bin and never deletes content. It is off until an administrator turns it on.
* Chkout writes only content WordPress will save exactly as approved, and refuses a change to a field holding HTML it could not put back, so every undo restores what was there. An undo leaves a draft Chkout created once anyone has saved it or set its featured image.
* While content editing is allowed, Chkout can list your pages, posts, WooCommerce products and product categories, drafts included, so it can find what you ask it to change.

= 0.4.2 =
* Landing pages keep their stylesheets, responsive images, accessible media and inline layout when served from this site, and a page's interactive modules load with the security policy they need.
* Landing pages show a returning visitor the pictures chosen for them as the page opens, where a page has any.
* Each update downloads the exact release WordPress checked against this site's WordPress and PHP versions.
* A release with a missing or malformed WordPress or PHP minimum is not offered.

= 0.4.1 =
* WordPress no longer offers the WordPress.org build in place of the version from Chkout's download link.
* Update checks work on sites whose address contains words Chkout's download links treat as bots.
* After a bulk update, WordPress no longer offers the version it just installed.
* A release that needs a newer WordPress or PHP than the site runs is not offered.
* View version details always describes the update WordPress will install.

= 0.4.0 =
* The plugin installed from Chkout's download link now checks Chkout for new versions, so WordPress offers updates on the Plugins and Updates screens like any other plugin, and auto-updates can be turned on. The WordPress.org build is unchanged and updates from WordPress.org.

= 0.3.0 =
* Serve Chkout landing pages on this site's own address, at `/chkout/<page>`, once landing pages are turned on for the linked channel. The page is fetched from Chkout by this site's server with a signed request; no WordPress post is created. Eligible public pages may be cached locally for up to 60 seconds.

= 0.2.0 =
* Automatically synchronise WooCommerce product, customer and order changes through signed webhooks.

= 0.1.0 =

* Add secure one-click connection and site-link management.
* Add the asynchronous Chkout tag with page, product and shopper context.
* Add WooCommerce funnel context, purchase events and order attribution.
* Add clone protection, disconnect handling and clean uninstall support.
* Add a settings dropdown for Production, Staging and Dev, with local connection reset when switching environments.
