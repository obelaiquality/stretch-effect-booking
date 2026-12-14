# AI channels plan: client booking in ChatGPT, and AI search (AIO)

Researched 9 December 2026. Full notes with sources: `research/chatgpt-client-booking.md` and
`research/aio.md` (local only; `research/` is not in git).

## 1. Can clients book through ChatGPT?

Yes in principle, as a **public ChatGPT plugin**. OpenAI renamed "apps" to "plugins" on
9 July 2026. Booking.com, Expedia and Yelp work this way. Three things decide if it works for
Ivan's clients:

1. **South Africa.** No source confirms that published plugins work for users in South Africa.
   The only exclusions found are the EEA, the UK and Switzerland. Check from a South African
   account: open chatgpt.com/plugins and try Booking.com or Expedia.
2. **Commerce rules.** Plugins may not sell services, subscriptions or credits; checkout must be
   on the studio's own site. So clients buy packs on the website, and the plugin only books
   against the balance they already have. That this counts as allowed is not confirmed.
3. **Review.** OpenAI verifies the business and reviews the plugin. No review time is published
   (one report: about 3 weeks). Demo or trial plugins are rejected, so the live site must exist first.

Custom connectors (Developer mode) are not realistic for clients: each person must set one up
by hand, and on ChatGPT they are documented for Business and Enterprise plans only.

**Design, when we build it:** a separate client endpoint (for example `/client-mcp`) with its
own OAuth audience and scopes, reusing the existing authorization server. Each client signs in
with their own account. Tools: `find_free_slots` (may be public), `my_balance`, `my_bookings`,
`book_session` (write, idempotency key), `cancel_booking` (destructive, explains the 24-hour
rule). No owner tool is ever reachable from it, and owner tokens and client tokens are refused
by the other endpoint.

The same server can also go to the **Claude connectors directory** (an automated scan, then a
"Community" listing). That is the lowest-effort directory.

## 2. AI search (AIO)

**Gate:** nothing can rank until the live `.co.za` site exists, `noindex` is removed there, and
Ivan has a Google Business Profile.

**Biggest technical blocker:** the site renders in JavaScript on hash URLs (`/#/…`). The
OpenAI and Anthropic crawlers do not run JavaScript, and every page looks like one URL.

### Technical work (codebase)
| Item | Impact |
| --- | --- |
| Pre-render the public pages (home, how it works, prices, FAQ, about Ivan, areas) to static HTML on real paths at build time; keep the booking app under `/book`, `/app` and `/admin` | High |
| `robots.txt` that allows OAI-SearchBot, ChatGPT-User, PerplexityBot, Claude-SearchBot, Claude-User and Googlebot; `sitemap.xml` | High |
| JSON-LD: `HealthAndBeautyBusiness` (LocalBusiness), Person (Ivan), Service + Offer in ZAR, opening hours, areaServed, sameAs Instagram. No AggregateRating (Google treats self-hosted business reviews as ineligible) | Medium |
| Title, description, canonical and social tags per page; fast pages | Medium |
| "How did you hear about us?" on signup; GA4 channel for AI referrers | Medium (measurement) |

The GitHub Pages demo keeps hash routes and `noindex`.

### Content (needs real facts from Ivan; no medical claims)
- A plain answer at the top of the home page: what assisted stretching is, where, who it is for,
  session length and price.
- An FAQ of 12 to 20 real questions (what to wear, how many sessions, pain, home visits, cancelling).
- About Ivan (training, experience), assisted vs own stretching, and one areas-served page.

### Off-site (Ivan's to do; drafts go to Ivan through Neil)
- Claim and complete a **Google Business Profile**, with the booking link to the site.
- Ask clients for **Google reviews** in their own words.
- **Bing Places** (Copilot and ChatGPT search use Bing data); same name, address and phone everywhere.
- Verify **Google Search Console** and **Bing Webmaster Tools** after launch.

### Not worth doing now (no evidence it helps)
llms.txt, NLWeb, MCP or ReserveAction markup for discovery, FAQPage markup for rich results
(retired by Google in May 2026; keep the FAQ as plain text), and paid "AI visibility" promises.

## 3. Order

1. Check plugins from a South African ChatGPT account (Neil, 5 minutes).
2. Rerun the owner connector test properly in chatgpt.com (not Codex): it shows whether Pro
   allows write actions.
3. AIO technical pass on a branch (pre-render, robots, sitemap, JSON-LD, measurement).
4. Ivan's off-site list, sent as a draft.
5. Client plugin last, only if steps 1 and 2 pass and the live site is up.
