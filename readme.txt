=== AppTivra – Mobile App Builder ===
Contributors: stackkettle
Tags: mobile app, woocommerce app, android app, push notifications, app builder
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.13.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn your WordPress website or WooCommerce store into an Android and iPhone app, with push notifications and in-app checkout.

== Description ==

AppTivra turns your WordPress site into a mobile app for Android and iPhone, published on Google Play and the App Store. It works for both kinds of sites:

* **WooCommerce stores** get a native shopping app (see below).
* **Any other WordPress site** (blog, news, business, school, community…) gets a website app: your whole website inside an app with your icon, colours and start-up screen, your menu as bottom tabs, pull to refresh, an offline screen and push notifications.
* **News and blog sites** can pick a native news app instead: your posts read like a news app (six home layouts, topics, search, saved posts, text size), loaded from your site's public WordPress posts.

= For WordPress websites =

* **A guided setup.** Press "Start setup", enter your email, and come back with your app made and connected. Then add your icon and colour, make a test app for your phone and publish, one step at a time. Your site's main menu becomes the app's tabs and your site icon its start-up logo, so the first version is ready to try straight away.
* **New post notifications.** Turn them on and everyone with the app gets a notification with the post's title, first lines and picture when you publish a new post. Tapping it opens the post in the app.
* **Send notifications any time**, now or scheduled, on apptivra.com.
* **Design and build on apptivra.com.** Layout (tabs, side menu, title bar or full screen), colours, buttons, the start-up screen, parts of the site to hide in the app, and Android and iPhone builds. AppTivra → Home links straight to each page.
* **Made for the app.** Pages opened in the app have no WordPress admin bar and get the CSS class `apptivra-in-app` on the body, so your theme can hide or change anything just for the app.

= For WooCommerce stores =

AppTivra builds a native mobile shopping app for your WooCommerce store: your products, categories, prices, sale badges, product options and cart, in your brand's colours, published on Google Play and the App Store.

The app reads your products and keeps the cart through WooCommerce's own Store API. This plugin adds the parts that need your website:

* **Customer accounts in the app.** Shoppers sign in, create an account and reset their password inside the app, using your store's own WooCommerce customer accounts. New accounts get their name and email filled in at checkout. Checkout in the app offers (or, if you choose, requires) "Create an account" with a password, and a shopper who makes one there is signed in to the app right after the order.
* **Checkout inside the app.** Shoppers pay on your own WooCommerce checkout page, with the app's cart, shown on the app's own screen without your website's header, menu and footer, in the app's colours. Every payment method and checkout plugin you already use keeps working. UPI and wallet apps open directly.
* **Order notifications.** Shoppers get "Your order is confirmed", "Your order is complete", cancelled and refunded messages on their phone, also when they ordered as a guest. Each notification is noted on the order, so you can see it was sent.
* **Product reviews in the app.** Signed-in shoppers write reviews in the app. They follow your WooCommerce review settings (reviews on or off, rating required, verified owners only) and WordPress's comment moderation, and appear on your website like any other review.
* **Account deletion.** Shoppers can delete their account in the app, as Google Play and the App Store require. Order details follow your settings in WooCommerce → Settings → Accounts & Privacy.
* **Guest orders in the app.** Shoppers who order without an account still see their orders in the app.
* **Design and build on apptivra.com.** AppTivra → Home links to your app's Design (home screen blocks, colours, layouts), Features, Notifications (send now or later, groups of shoppers, automatic messages), Builds and App settings on apptivra.com.
* **A guided setup.** Press "Start setup", enter your email, and come back with your app made and connected, with no keys to copy. Then five short steps take you to a test app on your phone and to the app stores.

Normal website visitors see no change: the app look on the checkout page is only used when the page is opened from the app.

= What you need =

* An AppTivra account (free trial; see [pricing](https://apptivra.com/pricing)). "Start setup" makes it for you.
* Your website on https.
* For the shopping app: WooCommerce 8.3 or newer.

== External services ==

This plugin connects to **AppTivra** (apptivra.com), the service that builds your mobile app and delivers its notifications. It only talks to AppTivra after you connect your store on AppTivra → Home (with "Start setup" or a connect key). Every request after that is signed with the store's connect key.

What is sent, and when:

* **When you press "Start setup":** your browser goes to apptivra.com with your site address, the address to come back to in your WordPress admin and your site's name (to suggest the app's name). You sign up or log in there. When you come back, the plugin sends AppTivra the one-use code it received and your site address, and receives the connect key.
* **While AppTivra → Setup is open** (after connecting): the plugin asks AppTivra what is done and what is next. When you save the second step, it sends the app name, the main colour and the icon picture you chose. "Make my test app" and "Send the email again" send only that request. AppTivra answers with your app's progress, plan and the download link of your test app. Nothing about your visitors or customers is sent.
* **When you follow a link to Design, Features, Notifications, Builds, App settings or the plans:** your browser opens that page on apptivra.com in a new tab, where you log in with your AppTivra account. The link contains your app's id and nothing else.
* **Twice a day while connected** (in the background, when you open AppTivra → Home, or when you press "Get latest settings"): your site address, the plugin and WooCommerce version numbers and the same menu links and site icon address as when connecting, to show your app's current name and type and get the settings of the "Get our app" banner and app links.
* **When you save a connect key or connect with "Start setup":** your site address and the plugin and WooCommerce version numbers, so AppTivra can check the key belongs to this site. Also the names and addresses of the top links in your site's main menu (or of your top pages) and the address of your site icon; for website apps AppTivra uses these once to set up the app's tabs and start-up logo.
* **When you publish a new post** (only while "New post notifications" is on): the post's title, the first lines of its text (or its excerpt), its address and the address of its featured image, to send the notification.
* **When an order changes status** (only orders of customers with an account, or orders placed in the app as a guest; and only while order notifications are on): the new status, the notification's title and message (which contain the order number), and either the customer number of the shopper's account or the random install id of the phone the order came from. AppTivra uses these only to find that shopper's phone and send the notification. No names, addresses, emails, phone numbers, items or amounts are sent.

The shopper's phone sends its own push token and install id to AppTivra when the shopper turns on notifications in the app.

AppTivra sends the notifications through Expo's push service, Google Firebase Cloud Messaging and Apple Push Notification service.

* AppTivra terms of service: https://apptivra.com/terms
* AppTivra privacy policy: https://apptivra.com/privacy

== Installation ==

1. In WordPress: Plugins → Add New Plugin, search for "AppTivra", then Install Now and Activate.
2. The setup opens by itself (later: AppTivra → Setup). Press **Start setup**, enter your email, log in or make your free AppTivra account, and choose the app's name. You come back connected.
3. Follow the steps: icon and colour, design, a test app on your phone, and publishing.

Already made a WooCommerce app on apptivra.com? Open your app → Settings → "Connect your WooCommerce store", press Make key, and paste the key on AppTivra → Home instead.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. Without WooCommerce your site gets a website app. With WooCommerce it gets a native shopping app.

= Do I need this plugin for the app to work? =

Website apps work without it, but the plugin makes and connects the app in one click and sends new post notifications. For WooCommerce shopping apps, sign-in, checkout with the app's cart and order notifications need the plugin.

= Does the plugin change my website? =

Only if you turn on the "Get our app" banner, a slim bar at the top on phones that visitors can close. Otherwise no: it adds REST routes for the app (under /wp-json/apptivra/v1) and a settings page. The checkout page only looks different when it is opened from the app, and pages opened in a website app only get the `apptivra-in-app` body class and no admin bar.

= Which payment methods work? =

All of them. Checkout happens on your own WooCommerce checkout page, so every payment gateway and checkout plugin you use keeps working.

= Does it store customer data on AppTivra? =

No customer names, addresses or emails are sent. See "External services" for exactly what is sent.

= Is the plugin free? =

Yes. The mobile app itself is built and run by AppTivra, which has a free trial and paid plans.

== Screenshots ==

1. AppTivra → Setup: five steps from connecting your site to a published app.
2. Checkout inside the app: your own checkout page in the app's look.
3. Home screen of a WooCommerce shopping app made with AppTivra.
4. AppTivra → Home: links to your app on apptivra.com and the app's settings for your site.

== Changelog ==

= 0.13.1 =
* The setup now also opens reliably on sites with an object cache, and a notice offers it when the plugin was uploaded over an older version.
* Clearer setup screen that shows the five steps before you start.

= 0.13.0 =
* New guided setup: it opens after you activate the plugin and takes you from connecting to a test app on your phone and publishing, one step at a time. Stop whenever you like: AppTivra → Home shows "Continue setup".
* Connecting only asks for your email first, then your password or a new account.
* Choose the app's name, icon and main colour inside WordPress.

= 0.12.3 =
* Tells WooCommerce that the plugin works with its high-performance order storage and block checkout, so WooCommerce no longer shows an "incompatible plugin" notice.

= 0.12.2 =
* Fixed: checkout opened with an empty cart when a shopper had signed out in the app but was still signed in on the website.

= 0.12.1 =
* Security: a checkout link from the app now shows a "Continue to checkout" page first, protected with a WordPress nonce. A link on its own never signs anyone in, changes a cart or connects an order to a phone.
* Security: accounts can only be made in the app when your WooCommerce settings allow customers to create an account.

= 0.12.0 =
* "Get our app" banner for phone visitors, off until you turn it on in your app's settings on apptivra.com. The script is part of the plugin and sends nothing anywhere.
* WooCommerce: product and category links can open in the app when it's installed. The plugin then answers /.well-known/assetlinks.json and /.well-known/apple-app-site-association for Google and Apple.

= 0.11.0 =
* Design, Features, Notifications, Builds and App settings now open on apptivra.com in a new tab instead of inside WordPress.
* Security: connecting is protected with a WordPress nonce, the app's account routes check the shopper's sign-in before they run, and checkout from the app never signs in staff accounts or replaces a website login without asking.

= 0.10.0 =
* Shoppers can delete their account in the app (Apple and Google require this). They confirm with their password; personal data is erased with WordPress's own erasers, so your WooCommerce privacy settings decide what happens to order details. Staff accounts can't be deleted this way.

= 0.9.0 =
* News and blog sites can choose a native news app on apptivra.com: posts with six home layouts, topics, search and saved posts. The plugin shows the right texts for it.
* The AppTivra home page refreshes the app's name and type twice a day.

= 0.8.0 =
* Works on any WordPress site, not only WooCommerce stores: sites without WooCommerce get a website app (your site in an app, with your menu as tabs and your site icon as the start-up logo).
* New post notifications: everyone with the app hears about a new post as soon as it is published (AppTivra → Home, off until you turn it on).
* Pages opened in a website app have no admin bar and get the body class `apptivra-in-app`.
* Notifications sent from WordPress can carry a picture.

= 0.7.3 =
* Security: every answer the app gets from the plugin now tells caches and CDNs never to keep a copy, so one shopper's account details are never shown to another on hosts that cache API answers.

= 0.7.2 =
* New look for AppTivra → Home: a clear start page before you connect, quick links to every part of your app after, and tidier settings.

= 0.7.1 =
* App checkout: "Create an account" starts ticked, and a shopper who creates an account there is signed in to the app (the new account's session lost the app's details before).
* App checkout pages have space at the bottom so the last box isn't cut off.

= 0.7.0 =
* New AppTivra menu: design your app, its features, notifications, builds and settings inside WordPress (the same pages as on apptivra.com).
* "Create my app": make your AppTivra account and app and connect this store in one go, without copying a key.
* The "Send a notification" box moved to AppTivra → Notifications, which can also schedule messages and choose groups of shoppers.

= 0.6.0 =
* Checkout in the app offers "Create an account" with a password (or requires it: AppTivra → Home → Accounts at app checkout). Shoppers who make an account there are signed in to the app after the order. Your website checkout does not change.

= 0.5.0 =
* Shoppers who are signed in can write product reviews in the app. Your WooCommerce review settings and comment moderation apply.

= 0.4.2 =
* Cash on delivery orders show "Pay on delivery" in the app until they are paid (they showed "Paid").

= 0.4.1 =
* Ready for the WordPress.org plugin directory: settings and app sign-ins are removed when the plugin is deleted; checkout styles are added the standard WordPress way.

= 0.4.0 =
* Checkout opened from the app shows only the checkout form, in the app's colours.

= 0.3.0 =
* Shoppers who ordered as guests see their orders in the app.

= 0.2.1 =
* A shopper signed out in the app checks out as a guest, even if the phone's browser kept an older website login.

= 0.2.0 =
* Checkout is filled in with the account's name and email.
* Order notifications also reach guests.

= 0.1.0 =
* First version: app accounts, checkout with the app's cart, order notifications, send a notification.

== Upgrade Notice ==

= 0.13.1 =
The guided setup opens more reliably and explains its steps.

= 0.13.0 =
New guided setup, from connecting to publishing.

= 0.11.0 =
Security improvements. App pages now open on apptivra.com.

= 0.9.0 =
Support for native news / blog apps.

= 0.8.0 =
Now also for WordPress sites without WooCommerce, plus automatic notifications for new posts.

= 0.7.3 =
Important security update for stores behind a CDN that caches API answers. Please update.

= 0.7.0 =
Design, notifications and builds now open inside WordPress under the new AppTivra menu.

= 0.6.0 =
Shoppers who create an account at app checkout are signed in to the app automatically.

= 0.5.0 =
Adds product reviews written in the app.

= 0.4.2 =
Cash on delivery orders no longer show as paid in the app.
