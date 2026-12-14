# Setup checklist: show up in Google, Bing and AI search

For Ivan Bond, The Stretch Effect. Written 14 December 2026. Do the items in this order.

"AI search" means answers from ChatGPT, Perplexity, Claude, Google AI Overviews and similar tools. None of these
steps buys a place. Answers change from one run to the next, so nobody can promise a position.

**Who does it:** Ivan does every item that needs an account, because the accounts and the listings must be his.
We prepare the words, the pictures list and the technical files.

## What exists today (checked 14 December 2026)

One search sample from South Africa, in a browser that was signed in to a Google account, so your results can differ.

| Item | State |
|---|---|
| Instagram (business) | Exists. It is first on Google and Bing for searches with your studio name. |
| Facebook | An account named "Stretch Effect" shows. We did not check if it is a Page or a personal profile. |
| Google Business Profile | **Not found** in Google Search or Maps. |
| Bing Places | **Not found** in Bing Maps. |
| Your own website | **None found.** The demo does not show, which is correct. |
| Directories (Yelp, Snupit, Hellopeter, Cylex) | **None found.** |
| Google reviews | **None seen.** |

- Google's AI Overview names the studio, and it has only Instagram and Facebook to read.
- Perplexity does not know the studio. We did not check ChatGPT.
- For "assisted stretching" and "stretch therapy" without your name, other stretch, physiotherapy and fitness
  businesses are in the Google map results. You are not.
- Other businesses in the United States and Canada use a similar name. A Google Business Profile with your address or
  service area helps to tell you apart.

## 0. Fix the facts first

- **What:** one short sheet with the exact business name, the address or service area, the phone number, the opening
  hours, the services, the prices and the Instagram handle.
- **Why it helps AI search:** tools compare sources. The same name, address and phone number everywhere makes it
  clear that all the listings are one business.
- **Cost:** free. **Who:** Ivan. **Time:** 30 minutes.
- **First step:** answer each `TODO(Ivan)` line in `web/src/config/business.ts` (we can send it as plain questions).
- **Settle these first, because public sources differ:**
  - **Hours:** your Instagram says every day, 09:00 to 21:00. The demo calendar has Monday to Saturday, from 06:00.
  - **Session length and price:** your Instagram says 35, 45 or 60 minutes. The demo sells 60 minutes only, at an
    example price of R550. A Google result showed "60 minutes, R300". We did not confirm that.
  - **Massage:** your posts offer it too. Say if the listings and the site must name it.
- **Decide now:** show a street address, or a service area only. If clients do not visit your address, use a service
  area and keep the address private.

## 1. Google Business Profile

- **What:** the free listing that shows in Google Search and Google Maps.
- **Why it helps AI search:** Google's own guide names it for local answers in its AI features. It is the most
  important item on this list. It does not need a website, so do it now.
- **Cost:** free. **Who:** Ivan. **Time:** 1 hour, then Google's verification (often some days, usually by video).
- **First step:** sign in with your own Google account at [business.google.com](https://business.google.com) and search
  for "The Stretch Effect" before you create it, so that you do not make a duplicate.
- **Category:** type "stretch" and take the closest category that is true. Do not pick a medical category such as
  physiotherapist unless you are registered as one. We did not confirm which categories Google offers for this work.
- **Services:** add "Assisted stretch session, 60 minutes" and the home visit, with your real prices.
- **Booking link:** add the booking page after the site is live (item 7).
- **Photos:** the logo, you at work and the studio. Only show a client who agreed to it.
- **Verification video:** plan to show your equipment, the street or area, and you at work. Record it in the Google flow.
- **Reviews:** see item 8.

## 2. Instagram bio, and the same details everywhere

- **What:** your Instagram profile, [the.stretcheffect.cpt](https://www.instagram.com/the.stretcheffect.cpt/).
- **Why it helps AI search:** it is a second public source for your name, area and service. We found no proof that AI
  tools cite Instagram, so treat it as support, not as the main source.
- **Cost:** free. **Who:** Ivan. **Time:** 15 minutes.
- **State now:** your bio already gives the name, the service, "Brackenfell, Cape Town", the offer and WhatsApp.
- **First step:** check that the number and the area are the same as in item 0. Put the website in the link field
  after launch.

## 3. Bing Places for Business

- **What:** the free listing for Bing and Microsoft Copilot.
- **Why it helps AI search:** Copilot uses Bing. OpenAI said in 2024 that Bing is one of the services behind ChatGPT
  search. That statement is old, but the listing costs nothing.
- **Cost:** free. **Who:** Ivan. **Time:** 20 minutes after item 1 is verified.
- **First step:** go to [bing.com/forbusiness](https://www.bing.com/forbusiness), sign in with a Microsoft account and
  choose the import from Google Business Profile. The import takes every listing on that Google account.

## 4. Buy the domain and launch the live site

- **What:** your own `.co.za` address with the booking site. See [AFRIHOST-SETUP.md](AFRIHOST-SETUP.md).
- **Why it helps AI search:** your own website is a main source for local answers. The demo cannot do this: it is
  set to `noindex` on purpose, so that it never competes with your real site.
- **Cost:** about R1,308 in the first year and R1,417 a year after that ([COSTS.md](COSTS.md)).
- **Who:** Ivan buys, we set up. **Time:** 20 minutes for Ivan, about a day for us.
- **First step:** check that the name you want is free on the Afrihost domain search.

## 5. Google Search Console

- **What:** Google's free report on how your site appears in search.
- **Why it helps AI search:** you can send Google your sitemap, see indexing faults and see search traffic, including
  Google's AI features.
- **Cost:** free. **Who:** Ivan owns it and adds us as a user. **Time:** 20 minutes.
- **First step:** at [search.google.com/search-console](https://search.google.com/search-console) add a **Domain**
  property for your domain, then add the TXT record that Google shows in your Afrihost DNS settings.
- **Then:** submit `https://www.<domain>/sitemap.xml`.

## 6. Bing Webmaster Tools and IndexNow

- **What:** the same kind of report for Bing. IndexNow is a free way to tell Bing that a page changed.
- **Why it helps AI search:** the "AI Performance" report shows when Copilot and Bing cite your pages. IndexNow can
  make Bing see changes sooner. We found no proof that IndexNow changes ChatGPT answers.
- **Cost:** free. **Who:** Ivan signs in; we add the IndexNow key file. **Time:** 20 minutes.
- **First step:** at [bing.com/webmasters](https://www.bing.com/webmasters) choose "Import from Google Search Console".

## 7. Link every listing to the site

- **What:** put the website and the booking page into Google Business Profile, Bing Places and Instagram.
- **Why it helps AI search:** it connects the listings to your own site, so a tool can follow one to the other.
- **Cost:** free. **Who:** Ivan. **Time:** 10 minutes.
- **First step:** in your Google Business Profile, edit the website and the booking link.
  Website: `https://www.<domain>/`. Booking: `https://www.<domain>/#/signup`.

## 8. Ask clients for real reviews, honestly

- **What:** Google reviews from people you really worked with.
- **Why it helps AI search:** review text is one of the things local answers draw on. How much it counts is not proven.
- **Cost:** free. **Who:** Ivan. **Time:** 2 minutes for each client, for as long as you work.
- **First step:** in your Google Business Profile, copy the "ask for reviews" link and send it to a client after a
  session, for example: "Thank you for coming. If you have a minute, an honest Google review helps me a lot."
- **Rules:** ask every client, not only happy ones. Give no discount or gift for a review. Do not write a review for a
  client, and do not ask a friend who was not a client. Answer each review politely, and do not mention anyone's
  health in your answer. Do not copy reviews into the website's markup.

## 9. Apple Business (Apple Maps, Siri)

- **What:** Apple's free business listing. It replaced Apple Business Connect in 2026.
- **Why it helps AI search:** it feeds Apple Maps and Siri.
- **Cost:** free. **Who:** Ivan. **Time:** 30 minutes, plus verification.
- **First step:** go to [business.apple.com](https://business.apple.com) and see if it offers a location listing for a
  South African address. We could not confirm this. If it does not, stop here.

## 10. Facebook page and South African directories

- **What:** a Facebook page, and free listings on a few directories, for example Snupit, Cylex, Brabys and Hellopeter.
- **Why it helps AI search:** more places that state the same facts. No study shows how much this counts.
- **Cost:** basic listings on Cylex and Brabys are reported as free. We did not confirm the price of Snupit or
  Hellopeter. Do not pay for a listing before you see that it brings clients.
- **Who:** Ivan. **Time:** 15 minutes each.
- **First step:** check that the "Stretch Effect" Facebook account is a business Page with the facts from item 0. Then
  search each directory for your name, and add the business if it is not there.
- **Also useful:** a mention on a local community page, a running or cycling club, or a gym that you work with. Ask
  them honestly. Do not post as somebody else.

## 11. Measure once a month

- **What:** the sign-up form now asks "How did you hear about us?". The answer shows on each client's page.
- **Why:** it is the simplest way to see if AI tools send you clients.
- **Cost:** free. **Who:** Ivan, with us. **Time:** 20 minutes a month.
- **First step:** ask ChatGPT, Perplexity, Claude and Google the same three questions, for example "Where can I get
  assisted stretching in Brackenfell?". Write down the date, whether you were named and which pages were cited. Ask
  each question three times, because the answers change.

## Before the live site goes public (our job)

1. Every `TODO(Ivan)` in `web/src/config/business.ts` is confirmed. The live build lists what is still open.
2. `VITE_SITE_URL` is the real address.
3. Confirm with Ivan that the home page wording "done safely" and "Recover faster" is what he wants to claim.
   Some Instagram captions speak of pain and injury. Do not copy that wording to the site or the listings.
4. Add a short privacy notice (see [AFRIHOST-SETUP.md](AFRIHOST-SETUP.md)).

## Not worth doing

- `llms.txt`: Google Search does not use it, and one large 2026 study found that most such files get no requests.
- Star ratings in the site's own markup: Google does not show stars for reviews a business publishes about itself.
- Paid "AI visibility" promises: the answers change from run to run.
