=== Malvyn Sheet Music Storefront ===
Contributors: malvyn
Tags: sheet music, sell sheet music, storefront, stripe, monetize
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell sheet music from your WordPress site. Visitors upload a song, pay your Stripe, and get a lead sheet, MusicXML and MIDI — you keep the margin.

== Description ==

**Open your own sheet-music shop for just $40.**

Malvyn Sheet Music Storefront turns your WordPress site into a sheet-music storefront. Your visitors upload a recording of a song, pay YOUR price through YOUR Stripe account, and receive a finished lead sheet on your site — while you keep the difference between your price and your wholesale cost.

**You are the merchant.** That is the whole design:

* **Your till.** Visitor payments go into your own Stripe account. This plugin creates the checkout with your keys and confirms the payment with Stripe before anything is transcribed. It never holds, routes, or touches your visitors' money — your customers, your refunds, your storefront.
* **Our fuel.** Transcription runs against prepaid credits stocked on this shop's own sheet-music shelf on your Malvyn account, bought wholesale at a flat 5 credits per song. Every shelf carries its own separate balance, stocked with its own $40 first load; you set the retail price on top.
* **Cost transparency, built in.** The pricing screen shows your wholesale credit cost beside the price you set, works out your margin per sale, and warns you in plain language before a price goes live below your cost.

**What the visitor gets** — three files, delivered on your site through a private tracking link, and copied into your Media Library:

* A printable lead sheet (PDF): the melody line and chord symbols.
* MusicXML, for notation software.
* A transcription MIDI file.

**What a lead sheet is — honestly:** a working musician's sheet — melody and chords — not a note-perfect full score of every instrument. Dense, loud recordings can fool the transcription. The recording must contain music: a silent or spoken-word recording cannot be transcribed and will fail (and its credits are refunded in full, automatically).

**How a sale works**

1. The visitor uploads a recording (MP3 or WAV, up to 6 minutes and 10 MB), optionally adds a song title, a words-by name, and lyrics text, ticks a consent box on the form, and sees your price. With that consent, the uploaded file is sent to the Malvyn service before payment, so it can be checked and the transcription prepared.
2. They pay on Stripe's hosted checkout, under your account.
3. The plugin confirms the payment with Stripe server-side — only then is the song submitted, by reference to the already-sent file, drawing 5 credits from your sheet-music shelf. The service probes the recording when it is sent, before anything is charged: over-length, over-size, or unreadable recordings are refused before payment, with no charge at all.
4. The visitor follows progress on a private tracking link (no account needed) and downloads the three files right on your page. The files also land in your Media Library.
5. If a transcription fails, your credits are refunded in full, automatically — and the sale is flagged in your Sales list, because refunding the visitor is yours to do from your Stripe dashboard.

**Dress your shop:** a guided setup step helps you show sample finished lead sheets in the storefront, so visitors can see exactly what a song looks like when it comes back before they buy.

**What you need to run your store**

* **A Malvyn account with a stocked sheet-music shelf.** Shelf credits are what every transcription spends: a flat 5 credits per song. The first load is $40 for 20 credits; reloads are $10 for 5 credits; credits are good for 12 months. When you stock the shelf, the store issues your shelf key automatically — that key, pasted into this plugin's Settings, is the only key the plugin uses.
* **Your own Stripe account.** Visitor payments are made to you, through Stripe Checkout sessions this plugin creates with your keys. Paste your publishable and secret keys into the plugin settings (test keys work for trying the whole flow first).
* **A page for the storefront.** Add the Malvyn Sheet Music Storefront block to a page, or place the `[malvyn_sell_ai_sheet_music]` shortcode. That page is your shopfront: the form, your per-song price, and the tracking view all live there.
* **Your price.** Set one per-song retail price. The pricing screen shows your wholesale credit cost beside your price and works out your margin before anything goes live.

**Who it is for**

* **Songwriters and artists** — sell lead sheets of your own songs to fans and fellow musicians, straight from your own site.
* **Music teachers and studios** — let students order lead sheets of the songs they are learning.
* **Choirs, bands, and worship teams** — give members a way to order transcriptions of your recordings.
* **Publishers and catalogue owners** — a storefront for made-to-order lead sheets from your catalogue.
* **Any site owner with musical traffic** — if people already visit for music, this gives them something new to buy.

**Guardrails that protect you**

* **Prepaid, always.** The storefront only sells what your shelf stock can cover. When the shelf cannot cover a song, selling pauses automatically and visitors see your paused message — never a paid order you cannot fulfil.
* **Payment before transcription, always.** No confirmed payment, no transcription, no exceptions.
* **A guided setup checklist** walks the whole hookup: connect your Malvyn account, stock your sheet-music shelf, dress your shop with sample sheets, set your price, connect Stripe (test keys first, if you like), and place the storefront with the block or the `[malvyn_sell_ai_sheet_music]` shortcode.

== Installation ==

1. Upload the `malvyn-sheet-music-storefront` folder to `/wp-content/plugins/`, or install the plugin through the WordPress plugins screen.
2. Activate the plugin.
3. Follow **Sheet Music Storefront → Setup**: it checks each prerequisite live and tells you what is missing.
4. In **Settings**, paste your Malvyn API key and test the connection; load prepaid credits onto your sheet-music shelf.
5. Paste your own Stripe publishable and secret keys (test mode first is fine) and test the Stripe connection.
6. Set your per-song retail price — the margin table shows your cost and what you keep.
7. Add the **Malvyn Sheet Music Storefront** block to a page, or use the `[malvyn_sell_ai_sheet_music]` shortcode. That page is your shopfront.

== Frequently Asked Questions ==

= What do I need before I can sell? =

Two prerequisites. (1) A Malvyn account with an API key and prepaid credits loaded onto this shop's sheet-music shelf — credits are the wholesale fuel every transcription burns, and each shelf carries its own balance, stocked separately. Creating the account is free, and your API key is issued automatically on your dashboard when you make your first load — no application, no waiting, no third-party developer account or provider key to buy. (2) Your own Stripe account, with its publishable and secret keys pasted into the plugin settings — Stripe is the till your visitors pay into. Opening a Stripe account is free and takes a few minutes. The storefront stays paused, showing your message, until both are in place and your shelf can cover a song.

= Who receives the visitor's money? =

You do. Payments are created on your own Stripe account with your own keys and settle to you like any other Stripe payment. The Malvyn service never sees or handles visitor payments; it only counts the credits each transcription spends from your shelf.

= What does a song cost me? =

5 credits, flat, per song — one price for any recording up to 6 minutes (10 MB). The rate is read live from your account and shown in the plugin. Credits are prepaid on your sheet-music shelf — a $40 first load (20 credits, which is 4 songs). The pricing screen turns that into a per-sale cost and margin in your own currency.

= How long are credits good for? =

Credits are good for 12 months from purchase. We email you a warning 90 days, and again 30 days, before any balance is due to lapse — an expiring balance never arrives as a surprise. Loads bought before 13 December 2026 keep the 24-month term they were bought under.

= What happens if a transcription fails? =

Your credits for that job are refunded in full, automatically, by the service — you never need to ask. The visitor's payment is separate: it sits in your Stripe account, so refunding the visitor is yours to do. The plugin flags the sale in your Sales list ("visitor paid — refund due from you") with a link straight to the payment in your Stripe dashboard.

= What if my shelf runs out mid-day? =

Selling pauses itself. The storefront checks your shelf stock before every checkout; when it cannot cover a song, visitors see your paused message instead of a checkout, and no payment is taken for a transcription you cannot start. Stock the shelf and selling resumes on its own.

= Why does the form ask the visitor to consent to a file transfer? =

When a visitor uploads a recording, the file itself is sent to the Malvyn service before payment so it can be checked and the transcription prepared — that way a recording the service cannot use is refused before any money moves, instead of after. Because the transfer happens before payment, the form explains it in plain language and asks the visitor to tick a consent box (unticked by default). Without that tick, the file is not sent and the sale does not proceed.

= How does the visitor get their sheet music? =

On your site. After paying, the visitor lands back on your storefront page, which becomes their private tracking link (an unguessable address — no account or email needed). The finished lead sheet (PDF), MusicXML and MIDI files appear there to download, and copies are also delivered into your Media Library.

= Does the sheet print the song's lyrics or a words-by credit? =

The engine writes down the music — melody and chords — and does not transcribe sung words. The song title the visitor provides is printed at the top of the lead sheet. A words-by name is kept with the order record, but a words-by credit is not printed on the sheet.

= I run WooCommerce. Does this use my WooCommerce checkout? =

Not in this version — and the plugin says so openly: it detects WooCommerce and notes it on the setup checklist. In 1.0.0, storefront payments run through the Stripe account you connect directly in the plugin settings. WooCommerce checkout integration is planned for a later version. Your WooCommerce shop itself is untouched either way.

= Can I test before going live? =

Yes. Stripe keys have a test/live switch in the settings. Use test keys and Stripe's test card (4242 4242 4242 4242) to run the full purchase flow end to end without real money.

= Which currencies can I sell in? =

USD, EUR, GBP, CAD, AUD, NZD, CHF, SEK, NOK, DKK, PLN, SGD, HKD, JPY and KRW — the currency you pick in settings is the currency your prices are in and your Stripe account charges in.

= Where are finished files stored? =

In your own site's Media Library, as regular attachments. They stay there even if you deactivate or uninstall the plugin. A visitor's uploaded recording is stored only until their job finishes, then deleted.

== External Services ==

This plugin connects to two external services, for two different jobs:

**The Malvyn generation service** (store.malvyn.ai) creates the sheet music. How a visitor's recording reaches the service depends on how it was provided, and the storefront form explains this to the visitor before anything is sent:

* **A recording uploaded through the storefront form:** the plugin sends the actual audio file to the service over HTTPS *before* payment, so the file can be checked and the transcription prepared. This transfer happens only with the visitor's informed consent: the storefront form carries a plain-language notice and a consent checkbox that is unticked by default, and the file is not forwarded unless the visitor ticks it. The transfer is authenticated with your account's API key. After the payment is confirmed, the job is submitted using a reference to that already-sent file — the service never fetches the recording from your site. If the visitor does not complete payment, the forwarded file is released and the service deletes it.
* **A recording submitted to the service by URL:** nothing is sent before payment. After the payment is confirmed with Stripe, the URL of the recording is sent to the service, which fetches the recording from that address itself.

In both cases, any title, words-by, or lyrics text the visitor provided is sent with the job submission, after payment. The service processes the job with our studio notation engine, reports its status, charges and refunds your prepaid shelf credits, and provides the finished files, which the plugin downloads into your Media Library. Separately, a copy of a visitor's uploaded recording sits in a private pending folder on your own site only until their job finishes, and is then deleted.

Malvyn generation service Terms of Service: https://store.malvyn.ai/terms
Malvyn generation service Privacy Policy: https://store.malvyn.ai/privacy

**Stripe** (stripe.com) takes the visitor's payment for YOU. The plugin uses your own Stripe account's keys to create a Checkout session and to read that session back and confirm payment before transcribing. Card details are entered on Stripe's hosted checkout and never touch your site or this plugin.

Stripe Terms of Service: https://stripe.com/legal
Stripe Privacy Policy: https://stripe.com/privacy

== Screenshots ==

1. The storefront on a page, as your visitors see it: upload a recording, add the optional song details, see your price, and check out through your own Stripe — with sample sheets dressing the shop.
2. The Setup checklist: connect your account, stock your sheet-music shelf, dress your shop with sample sheets, set your price, connect Stripe — each checked live, with the shop's open/paused state up top.
3. The Sales list: every visitor purchase with what they paid, the credits it burned and got back, its status, links to the three delivered files, and a refund-due flag with a link to the payment in Stripe when a transcription failed.
4. The visitor's tracking view: after paying, the visitor follows progress on a private link — no account needed — and downloads the lead sheet, MusicXML and MIDI right on your page.

== Changelog ==

= 1.0.0 =
* Initial release: sell sheet music from your own WordPress site.
* You are the merchant: visitors pay your own Stripe account through Stripe Checkout; payment is confirmed server-side with Stripe before any song is submitted.
* Prepaid wholesale credits on the shop's own sheet-music shelf (5 credits per song, flat), with a per-song stock guardrail — selling auto-pauses when the shelf cannot cover a song, showing your own paused message.
* Owner pricing with cost transparency: wholesale cost panel, live margin calculator, and below-cost warning.
* Three deliverables per song — lead sheet (PDF), MusicXML and MIDI — imported into your Media Library and delivered to the visitor on a private tracking link, in that order.
* Informed consent for the pre-payment file transfer: when a visitor uploads a recording, the form explains in plain language that the file is sent to the Malvyn service before payment so the transcription can be prepared, and the visitor must tick an unticked-by-default consent box before anything is forwarded — no tick, no transfer, no sale.
* Pre-charge refusals mapped to plain visitor messages: recordings over 6 minutes, over 10 MB, or unreadable are refused before any charge.
* Guided five-step setup checklist: connect your account, stock your shelf, dress your shop with sample sheets, set your price, connect Stripe and open your shop.
* Failed transcriptions refund your credits in full, automatically; the sale is flagged in the Sales list as a refund due from you to the visitor.
* Gutenberg block and `[malvyn_sell_ai_sheet_music]` shortcode sharing one storefront, with owner design controls (accent colour, layout, button label).
