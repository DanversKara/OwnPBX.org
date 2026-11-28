# Business cards (Plugin)

> **Plugin (`web-widgets`)**: Part of the web-widgets plugin from the official catalog. Enable it under **Integration → Plugin Catalog** (see [Plugin system & developer guide](plugin-development.md)).

**Integration → Business Cards** (`/business-cards`) issues a personal card page per
person. The page lives on this PBX and holds only what you chose to put on that card.
Print the QR on a paper card, or write the link to an NFC tag — the person you hand it
to opens your details in a browser, saves you to their contacts, or calls you through
the browser without ever seeing your number.

## One link per person

Every card gets its own link, and the link is the whole access control:

| | |
|---|---|
| **Link** | `/card/<32-hex-characters>` — 128 bits, unguessable. There is no list of cards and no way to browse to one. |
| **Shown once** | The link and QR are shown exactly once, at creation. Only a SHA-256 hash of the token is stored, so a stolen copy of the database yields no working links. Save the QR when you create the card. |
| **Re-issue** | If you lose the link, re-issue the card. That kills the old QR and link immediately and shows you a new one. |
| **Withdraw** | Revoking a card makes its QR and link open nothing. Deleting it removes it entirely. |

Give a different card to each person. If one leaks, you withdraw that one and nobody
else is affected.

### PIN (optional second factor)

A PIN is available per card, default off. It exists for a card whose QR might be
photographed over your shoulder: the token alone is not enough, the visitor must also
know the PIN.

The NFC tag can carry the PIN in `?k=`, so a tap still opens the card while a
photograph of the QR alone does not. A PIN is deliberately not the only gate — four
digits is ten thousand guesses and bots walk that in an afternoon — so the token stays
the secret and the PIN is a second factor.

## What is on a card

| Field | What it is |
|-------|-----------|
| Name, job title, company, tagline | The header, which reads like a CV: who you are, what you do, where. |
| Photo and header image | Uploaded from the editor. Photos are re-encoded before they are stored (what lands on disk is pixels and nothing else), max 6 MB, kept in `web/assets/images/cards`. |
| Accent color | The card's highlight color. |
| Lines | One row each, in the order you set: **text**, **link**, **email**, or **phone**. Each has an icon, a label, and a value — for example "Direct line" and "WhatsApp" as two phone lines. |

### Save to contacts (vCard)

Every card offers a **vCard download** (`/card/<token>/vcard`), so the person you handed
it to keeps you in their phone rather than in a browser tab. It is vCard 3.0, because
iOS and Android both read it without complaint where 4.0 is still patchy.

Its fields are filled in separately from the lines shown on the page, on purpose: an
address book wants one number it can dial and a surname to file you under, while
"Direct line" and "WhatsApp" are both phone lines on a page and only one belongs in
`TEL`. Left blank it still works, falling back to the name on the card, split at the
last space so "Kara Danvers" files under Danvers. The card's own link travels in it,
so whoever saved you can reopen the page later.

## Call me from the card

Attach a [website call widget](web-widgets.md) to a card and the page gains a call
button. A visitor talks to you from the browser over WebRTC, without a phone or an
app, and never sees your number — the call enters the PBX like a call from a trunk,
through the widget.

| Setting | Meaning |
|---------|---------|
| Call enabled | Whether the card shows the call button at all. |
| Daily call limit | How many calls the card may place per day (default 5). A card is a public link, so a limit is not optional. |

## Limits and the view log

| Setting | Meaning |
|---------|---------|
| Max views | How many times the card may be opened (0 = unlimited). |
| Expires | A date after which the link stops working. |
| Active / revoked | Revoking withdraws the card at once; the QR and link open nothing. |

Every open is logged — IP, browser, referrer, and whether it succeeded — and the log is
kept for 365 days, so you can see who opened a card and when. Guessing is rate-limited:
60 opens per hour per IP, and 10 wrong PINs per hour.

## Sub-accounts

Cards belong to an owner, on the same ownership billing already uses. A sub-account
(a reseller's customer, for example) manages its own cards and sees only its own — it
cannot open, edit, or withdraw another account's cards. The same ownership applies to
[web widgets](web-widgets.md).

## If a photo will not save

The photo folder is created at install (`web/assets/images/cards`, owned by `www-data`).
If you see "The image could not be saved to `/opt/aipbx/web/assets/images/cards`", the
folder is missing — the error names the command that fixes it. The usual fix is to
create it and hand it to the web server user:

```bash
mkdir -p /opt/aipbx/web/assets/images/cards
chown www-data:www-data /opt/aipbx/web/assets/images/cards
```

(Adjust `/opt/aipbx` if you installed elsewhere.)
