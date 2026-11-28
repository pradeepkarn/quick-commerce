# Personalised (made-to-order) products: the rules

Any seller can sell a personalised product: a lamp with names on it, a photo frame, a nameplate. On the product they
list the details the customer gives when ordering. Customers fill them in on the product page, and the seller reads
them on the order.

The rules are enforced in code by `App\Personalisation\PersonalisationRules`. Seller product forms, admin approval, the
catalog import and customers' answers all go through it, so this page and the code can't disagree.

## What a seller may ask for

Only what goes on the product:

| Type  | For                                                         | Limits                                    |
|-------|-------------------------------------------------------------|-------------------------------------------|
| Text  | Names, initials, a short message, a title such as "Dr."     | 1–120 characters (seller sets the limit, 40 by default) |
| Date  | A birthday, anniversary or wedding date to print            | A real calendar date                      |
| Photo | One photo to print or engrave                               | JPG, PNG or WebP, up to 8 MB              |

- At most **5 details** per product, and at most **1 photo**.
- Each detail has a name of 2–40 characters (what customers see), and is required or optional.
- An optional hint (up to 140 characters) and, for text, an example answer (up to 60).

## What no seller may ask for

A detail's name, hint or example cannot mention any of these:

- **Identity documents:** Aadhaar, PAN, passport, voter ID, driving licence, any ID number or KYC
- **Bank and payment details:** bank, account number, IFSC, UPI, GPay, Paytm, PhonePe, card number, credit/debit card, CVV, expiry
- **Passwords and codes:** password, passcode, PIN, OTP, login, username
- **Contact details:** phone, mobile, WhatsApp, email, address, pincode, location, Instagram, Facebook

Sellers don't need any of these. Khilauna gives them the delivery address with the order, and they reach the
customer only through Khilauna's support messages. The full word list is `PersonalisationRules::BLOCKED_TERMS`. Words
are matched whole, so "Spinner colour" passes while "Your PIN" doesn't.

## Customers' answers are screened too

Even when a detail is worded harmlessly, a text answer is refused if it contains an Indian mobile number, an email or
UPI ID, a 12-digit (Aadhaar-like) number, a PAN, an IFSC code, or a card number (checked with the Luhn test, so long
order numbers still pass). The customer sees: "Please do not enter phone numbers, email, ID, bank or card details here.
Write only what goes on the product." A note under the form says the same before they type.

## Where it happens

- **Seller, add product (step 3):** the "Made to order (personalised)" box. It has quick-add buttons (Names, Message,
  Date, Photo, Other text), the allowed and not-allowed lists, and a preview of what customers will be asked. Rows
  that break the rules stop the step, with the reason shown on the row. Submitting to QC checks them again.
- **Seller, edit product:** the same box. On an approved product the change waits in pending changes until QC
  approves it, and customers keep seeing the live version until then.
- **Seller product list:** a "Made to order" badge. Sellers who only list on someone else's product see what
  customers will give them.
- **Admin QC review:** a "Made to order" section lists every detail (pending and live), and flags any that ask for
  something not allowed. Approval is blocked while the details break the rules, and `Product::approve()` refuses them
  as well.
- **Catalog import:** fields in the import's content file are imported only while the product has none, so a seller's
  own edits win. Fields that break the rules are left out, with a warning in the run log.
