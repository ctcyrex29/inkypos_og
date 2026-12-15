# InkyPOS on Google Play: listing and forms

Everything Play Console asks for, ready to paste. App: **InkyPOS** (`com.inkgenius.inkypos`), the cashier till built from `apps/pos`.

Graphics in this folder:
- `icon-512.png`: app icon (512 x 512)
- `feature-graphic.png`: feature graphic (1024 x 500)
- Phone screenshots (at least 2, up to 8): take them on the phone from the installed app. See "Screenshots" below.

## Create app

| Field | Value |
|---|---|
| App name | InkyPOS |
| Default language | English (United Kingdom) – en-GB |
| App or game | App |
| Free or paid | Free (businesses pay for the subscription outside the app) |

## Store listing

**App name (30):** `InkyPOS – Point of Sale`

**Short description (80):**
`Fast point of sale for shops and restaurants. Works offline, syncs when online.`

**Full description (4000):**

```
InkyPOS turns an Android phone or tablet into a fast, reliable till for your shop, supermarket, pharmacy or restaurant.

SELL EVEN WHEN THE INTERNET IS DOWN
Every sale is saved on the till first, so you keep selling through network outages and load shedding. Sales sync to your back office automatically as soon as the connection returns.

QUICK, SECURE CASHIER LOGIN
Each cashier unlocks the till with their own PIN, no internet needed. The till locks itself when left alone, and every sale is recorded against the cashier who made it.

BUILT FOR HOW YOU GET PAID
• Cash with automatic change and one-tap note amounts
• USD and ZWG, with your own exchange rates
• EcoCash, card and other payment types, with references
• Split payments and split bills

FAST CHECKOUT
• Scan barcodes with the phone camera or a USB/Bluetooth scanner
• Search products by name or tap them by category
• Weighed goods, product options and notes
• Name the customer on the sale

RESTAURANTS
• Open orders and tables
• Kitchen screen for tickets
• Split the bill between guests

RUN YOUR BUSINESS
• Shifts with cash drawer counts
• Receipts, reprints and refunds
• Stock levels that update with every sale
• Back office in your browser for products, prices, staff, reports and more

InkyPOS is made in Zimbabwe by InkGenius Technologies. A business account is needed: register your business at inkyposog.vercel.app, then a manager signs in once on the till to connect it.
```

**App category:** Business
**Tags:** Point of sale, Business management, Retail
**Contact email:** ctcyrex29@gmail.com
**Contact phone:** +263714076740 (optional)
**Website:** https://inkyposog.vercel.app
**Privacy policy:** https://inkyposog.vercel.app/privacy.html

## Screenshots

Take 4–6 portrait screenshots on the phone (power + volume down), with a demo business that has real-looking products:
1. Lock screen with the PIN keypad
2. Home screen
3. Checkout with a few items in the cart
4. Payment step (cash with change)
5. Receipt
6. Sync screen

## App content (Policy → App content)

**Privacy policy:** https://inkyposog.vercel.app/privacy.html

**App access:** "All or some functionality is restricted". Google's reviewers need a working login. Give them:
- Name: `Demo till`
- Instructions: "1. Open the app. 2. Sign in as manager with the email and password below, choose register 'Main till'. 3. On the lock screen tap the cashier 'Google Reviewer' and enter the PIN below."
- A demo business **made for Google** (not a real shop): manager email + password, and a cashier with a PIN. Create it in the back office before submitting, and keep it active.

**Ads:** No, the app does not contain ads.

**Content rating questionnaire:** Category "All other app types". Answer No to violence, sexual content, language, controlled substances, gambling. "Does the app allow users to interact or exchange content?" No (staff use a shared business till, no user-to-user messaging). "Does the app share the user's location?" No. Expected rating: Everyone / PEGI 3.

**Target audience:** 18 and over (a business tool). Not designed for children.

**News app:** No. **Government app:** No. **Financial features:** none of the listed ones (it records the shop's sales; it is not a bank, loan, payment provider or wallet). **Health:** No.

**Data safety:**

| Question | Answer |
|---|---|
| Does the app collect or share user data? | Yes, collects |
| Is all data encrypted in transit? | Yes |
| Can users request that data is deleted? | Yes – https://inkyposog.vercel.app/privacy.html#delete |

Data types collected (none are shared with third parties, none used for ads):

| Data type | Collected | Purpose | Optional? |
|---|---|---|---|
| Personal info → Name | Yes | App functionality, Account management | Required |
| Personal info → Email address | Yes | Account management | Required (managers) |
| Personal info → Phone number | Yes | App functionality (customer records) | Optional |
| Financial info → Purchase history | Yes | App functionality (the shop's sales records) | Required |
| App info and performance → Other (device ID for the registered till) | Yes | App functionality, Security | Required |

Not collected: location, contacts, photos/videos (camera images are only read on the phone for barcodes), audio, messages, health, web browsing.

**Account deletion URL:** https://inkyposog.vercel.app/privacy.html#delete

## Testing before production (personal accounts)

New personal developer accounts must run a **closed test with at least 12 testers for 14 days** before applying for production. Plan:
1. Test and release → Testing → Closed testing → create track "Pilot".
2. Add testers by Google account email (create a Google Group or email list of at least 12 people: staff, friends, pilot shops).
3. Upload the production `.aab` to that track and roll out.
4. Testers join via the opt-in link, install from Play, and use it over the 14 days.
5. Then Dashboard → "Apply for production".

## Build

On expo.dev → InkyPOS → Builds → **Build from GitHub**: platform Android, profile **production**, branch main. The result is an `.aab`, signed by Expo's managed key. Play App Signing takes over the app signing key on the first upload.
