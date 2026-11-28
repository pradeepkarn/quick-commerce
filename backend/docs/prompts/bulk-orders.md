# Bulk and corporate enquiries

A customer who wants many pieces (a company's gifts, a wedding's return gifts, an event) tells us what they need on
`/bulk-orders`. The Khilauna team replies in the customer's support case, on the website. When it is agreed, the
customer orders through the normal cart and checkout; a special price is given as a coupon for that customer.
**The order system does not change.**

Approved 2026-11-14 (this replaces the earlier quote-and-order plan).

## Decisions

- **One form for both:** a choice at the top, "For my company" or "For an event or family". Company enquiries also
  ask for the company name, GSTIN (optional) and whether a purchase order number is needed.
- **Minimum 10 pieces.** Fewer: the form points to the normal cart.
- **Signing in with the mobile OTP is the last step.** What was typed (and the files) is kept while they sign in;
  their account is how we reach them, so the form has no phone or email boxes.
- **Text is screened** like comments and personalisation: no phone numbers, emails, UPI IDs, bank, card or ID numbers.

## The form

| Everyone | Company only |
|---|---|
| Occasion: Diwali / festival, wedding, birthday, baby, office event, other | Company name |
| Designs: pick up to 5 from the shop, or describe what you want | GSTIN (optional, checked format) |
| How many pieces (10 or more) | Purchase order number needed (yes / no) |
| Personalisation: none, the same on every piece, different on each piece | |
| Files: a logo (PNG, JPG, SVG, PDF), a names list (Excel or CSV), up to 5 reference pictures | |
| Needed by (a date at least 3 days ahead) or no fixed date | |
| Delivery: one address, or several (how many, which cities) | |
| Budget per piece (optional), packaging (standard, gift-wrapped, gift box), notes (up to 1,000 characters) | |

## What happens

- The enquiry is saved (reference `ENQ-2026-0001`) with its files on the private disk, and opens a support case in a
  new category **Bulk / corporate enquiry** (not offered in the normal support form). The case's first message is
  the enquiry summary; the conversation, replies, unread badges and emails are the support system's own.
- The customer lands on the case, and sees it under My support.
- **Admin: Support → Enquiries** (`support.view`): tabs New, In discussion, Done, Closed with counts; each enquiry
  shows the full sheet (printable), the files, a link to its support case, and a status the team sets.
- **Ways in:** the footer, the personalised lamps page, and a short "Ordering 10 or more?" line on product pages.
- The page is ready for search like the personalised lamps page: own title and description (Admin → SEO), FAQ data,
  in the sitemap.

## Not doing

Quotes, proforma invoices, design proofs and special checkout on the site; payment by bank transfer. Prices go in
the conversation and coupons.

## Tests

Form checks (10 or more, dates, GSTIN, files, screening, company fields only for companies), sign-in at the end keeps
the answers and files, the enquiry and its support case are created and linked, customers cannot see other people's
enquiries or files, the admin list, counts, statuses and permissions, the page's SEO and sitemap.
