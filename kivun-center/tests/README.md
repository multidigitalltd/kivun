# Tests

## Running them

```bash
cd kivun-center
composer install          # once
npm ci                    # once — the asset check needs the build tools
composer check            # lint + unit tests + asset check
```

Individually:

| Command | What it checks |
| --- | --- |
| `composer lint` | PHPCS, WordPress standard. `tests/` is excluded — the bootstrap reimplements WordPress functions, so rules like "use `wp_strip_all_tags`" are meaningless there. |
| `composer test` | The unit tests below. |
| `./bin/check-assets.sh` | That `*.min.css` / `*.min.js` are the ones built from the sources in this commit. |

All of them run in CI — but only on a push to `main` or `develop`, or a pull
request aimed at one of those. A push to a working branch with no pull request
open starts nothing, so run `composer check` before pushing rather than waiting
for a run that will not happen.

## Why these tests and not others

There is no WordPress here — no database, no install. The units covered are the
ones that have actually gone wrong on this site, and every one of them failed
*silently*: nothing on screen looked broken, and the cost only showed up later
as a lead on the wrong desk or a campaign that looked quiet.

| File | What it pins down | What went wrong before |
| --- | --- | --- |
| `CoordinatorsTest.php` | The rota that shares candidates between coordinators. | A share is invisible until somebody counts a month later, so the split is checked over a hundred submissions rather than by eye. |
| `PhonesTest.php` | Matching a dialled number; reading the switchboard's dates; the call filters. | A landline that did not match filed calls against no number at all. `12/09/2026` read the American way put a call in December. |
| `FormsRouterTest.php` | Which submissions belong to the jobs coordinators. | The rota was consulted for every form carrying a gender field, which swept in the landing pages and skewed the split for the candidates it was built for. |
| `MailerTest.php` | That the letters are right-to-left documents, and that the sign-off names the coordinator. | A letter only looks wrong in somebody else's inbox. |
| `FormSubmissionDetailsTest.php` | Extra answers through generic capture, Kivun leads, and free/paid course registration, including multiple choices and mapped hidden fields. | Form actions saved only their mapped fields, discarding other answers. |
| `SubmissionDetailsTest.php` | Complete, escaped, read-only visitor details, including existing records and multiline answers. | The lead lists showed staff notes while hiding saved visitor answers. |
| `MultiFilterTest.php` | Reading a filter that may hold several choices: ids and names, one or many, and what survives to reach the query. | Everything downstream builds an IN clause from whatever comes back. A zero kept by accident matches nothing and reads on screen as "there are no leads"; a blank name quietly pulls in every lead that never gave one. |
| `LeadStatusTest.php` | Which statuses count as somebody's decision, what the control shows for one that is nobody's, what clearing a status puts back, and that the filter's "לא טופלו" expands into the words the rows are actually stored as — a waiting-list sign-up among them, which is shown and still waiting. | Every lead is stored with a status the moment it arrives, so the label under the dropdown read "ליד חדש" on the lead nobody had opened and on the one worked through yesterday — the column answered the one question it was added to answer with the same word every time. Hiding those statuses is cheap; what is not is the rest of the system reading them, so the vocabulary, the dashboard count and the filters still have to find the rows. |
| `GenderFilterTest.php` | That the leads list's gender filter and the rota's split agree about every value a form might send, and that the SQL is built from one list of words. | "male" is inside "female", "man" inside "woman", "נער" inside "נערה". A men's filter that matched on substrings alone would list women, and it would look right until somebody read the names. |
| `LeadHandlerTest.php` | That the coordinator the rota picked is remembered for the rest of the request, shown by name, and written to a column that lines up with its placeholder — that a lead the rota never placed is filed against the address its own page sends leads to, and that a lead can be given to somebody by hand — to one of the coordinators and nobody else. | The split was invisible after the fact — the only trace was one option the next submission overwrote. Reading the choice back by asking the rota again would answer with the *next* person and skew the very split it reported on. |
| `PromoShortLinkTest.php` | That the WhatsApp promo carries the short link: built around it when the message is written, corrected on save if the code changed in between, and swapped into a message written around the long URL. | Copying that message is how these links are actually shared. A short link that existed only in the campaigns table, while every message still carried three lines of percent-encoded Hebrew, would be a feature doing nothing where it was wanted — and nothing on screen would say so. |
| `CampaignPromoTest.php` | That a campaign's links share one WhatsApp message, each with its own address: a new link takes the first message, a change on any link reaches all of them and nobody else's campaign, old campaigns are brought to their first message once, and one publisher's code is never replaced inside another's (`/go/eng` in `/go/eng-2`). | Every publisher of a campaign was sending different words. The address is the one thing that must differ — it is how a lead is credited — and a careless replace of a code that starts another one would send that publisher's readers to nobody's link. |
| `NewspapersTest.php` | That a newspaper ticked on a campaign is given a free number — active, with nothing assigned in its dates, the one rested longest — for a calendar month, as the same assignment the phones tab makes with the newspaper as its medium; that one with a number in the campaign already is not given a second; that one left without is reported with the reason; that a newspaper with a number stays open to book for a later month; that two requests saving at once do not share a number, and a double submit does not give two; and that the list starts once from the named media already used. | The client asked to stop picking numbers by hand for every newspaper. A number given while another period holds it makes every call on it ambiguous, and one given for longer than a month is a number that never comes back to the pool. |
| `LeadWebhookTest.php` | That every new lead — and a job application, from its own table — is sent in the shape the client's management system documented, those fields first and always present; that anything else the site knows (and a landing page's questions) arrives in fields of its own without overwriting one; that the Holland questionnaire goes without its message and answers, and a CV stays on the site; that "existing" is a success, a refusal (even with a 200) is not retried, and an outage is, up to a limit; that a 200 which is not the documented answer (a maintenance or login page, an empty body, other JSON) is not taken for "received" — by the log or the test button — and is tried again; that a lead with no phone and no email is not sent; that a lead is queued once and nothing is queued with no address; that the log is short and never holds the address; that the test button needs an administrator and a phone or email; that every path that files a lead announces it; and that the older generic webhook ("n8n / Zapier / Make") is gone, so the settings have one address leads go to. | The client asked for every form on the site to reach their system. A lead that silently fails to arrive is a person nobody calls back, and the address carries a key, so it must never leak into the log, the code or a test. |
| `SecurityHardeningTest.php` | That a leads-only reader stays out of campaigns, numbers and newspapers; that an author edits only posts they may edit (save, duplicate, archive, landing form), waits for review without `publish_posts` and uploads only with `upload_files`; that a lead, and the sign-ups box, are for whoever may read the leads; that a stored CV has an unguessable prefix; that a disabled publisher picks no coordinator; and that the WhatsApp text and the settings page's remote list are parsed or escaped, not run — in the built file too. | The doors the 2.69.1 security review found open. Each was a request a lower role could send by hand while the screen hid the button, so the test holds the handler, not the screen. |
| `SessionDatesTest.php` | That a recurring workshop's dates are kept as real dates, once each, earliest first, and only while the switch is on; that sign-up is for the nearest date not passed — the day itself included — and moves on the day after; that with dates the dates decide, not "open until"; that the page names the nearest date and the ones after it; that the places are counted per date; that a sign-up keeps its date, is a duplicate only within that date, and its mail names the date; that after the last date a sign-up waits for the next cycle with no date; that the leads filter takes a workshop and a date together, drops anything else, and reaches the export; that the filter's choices are what people signed up for; and that the date is sent to the management system. | The client runs the same workshop several times a month. A sign-up filed under the wrong date is a person expected on a day they are not coming, and a list of attendees that cannot be cut by date is a list nobody can use at the door. |
| `LeadsExportFiltersTest.php` | That every filter on the leads table (content, type, status, gender, city in every spelling, search, dates) is a condition, read by one function for the table and the export; that the export button carries them all and the export's query holds them, whole; and that asking the table for the Holland type cannot put the questionnaire in a file. | The client exported a filtered table and got every lead. A file wider than the screen is read as the screen, and nothing in it says otherwise. |
| `PublishersTest.php` | That a publisher ticked from the fixed list becomes a complete link — destination, UTM, arrival label, short code, the campaign's message with its own address — that nothing is added twice or half made, that publishers already in a campaign are known by their link's label, that one added by hand is kept on the list once, that the list starts from the publishers the campaigns' links already had (once per source, medium and id, by the name used most), and that a publisher whose link could not be made is reported with its reason, never as already in the campaign. | The point of the list is to stop the same publisher being typed again under every campaign. A link made from it that differed from one saved by hand — no short code, the wrong message — would be a second kind of link in the same table. |
| `ShortLinkTest.php` | What a short code may contain, that a generated one has no characters that get read wrong, and that editing a link keeps the code it already has. | Hebrew in the code would percent-encode into the same noise the short link exists to replace. And a code regenerated on every save breaks every link already sent out — silently, because the screen shows the new one and looks right. |
| `MercazJobFieldsTest.php` | What a job must carry before it is broadcast, and reading the warnings their API returns. | Their API takes a job with no settlement, type or number, answers 201 and files it where nobody can find it. 23 jobs went up that way and neither end said a word. |
| `JobVocabularyTest.php` | That every job type and feature we offer exists in their vocabulary under that exact name, and that the posting form collects what the broadcast needs. | Terms are matched across the two sites by name, so one wrong letter drops the field silently — `אדרכילות/בנייה` sat in the seed list with its letters transposed. |
| `AiImageSizeTest.php` | The shape a generated cover is saved at: the configured size, the crop that produces it, and the ratio written into the prompt. | A content page renders its hero at the image's own ratio, so a 16:9 cover filled most of the screen before the first line of text. The crop that fixes it fails quietly — a box a few pixels out still produces a picture, just a squashed one. |
| `FilledJobTest.php` | That a filled job still shows its form and says why, and that the candidate's letter and the coordinator's notification both know the role was taken. | A filled job closed its form, turning away the people worth calling about the next one like it. Three files have to agree, and a disagreement only shows as a letter promising to be in touch about a job that is gone. |
| `CitiesTest.php` | The client's city list in their order with "אחר" last, that every public form offers it in place of the text box, that "אחר" opens a hidden, disabled box, and that the lead is stored with the city typed there. That the Elementor script is loaded only with Elementor Pro, handed the same list, and built and checked like every other asset. That the console's city filter offers the list and reads every old spelling (י"ם, יורשלים, פ"ת) as its city, without guessing at towns off the list. That "אחר" opens the towns filed under it, once each with their count, narrows to the ones chosen there, and that an old bookmark is shown where it belongs. | The same town typed five ways is five towns in the city filter. And a lead stored as "אחר" is a filter that filters nothing — the box has to reach the server under the name the handler reads, which nothing on screen shows. |
| `NonceRefreshTest.php` | That a visitor can get a fresh nonce from an endpoint no cache keeps, and that the script sends a submission refused for its nonce once more with it — once, and only for that refusal. | LiteSpeed served a landing page cached 56 hours earlier, with a nonce dead for 32 of them: every enquiry on it came back "פג תוקף החיבור". Nothing on the page looked wrong. |

## `bin/check-assets.sh`

The site loads `frontend.min.css`, not `frontend.css`.

A release once shipped a stylesheet that did not contain the fix it was
released for: `node_modules` was missing, `cleancss` was not found, and the
failure was swallowed by a pipe so the build reported success. The fix was in
the source, committed, reviewed and released — and the site could not see it.
It was reported again as unfixed.

The check rebuilds into a scratch directory and compares. It touches nothing.

## Adding a test

Stubs live in `tests/bootstrap.php`. Add what the unit under test actually
calls, and keep the stub faithful to WordPress — `sanitize_textarea_field()`
there really does destroy percent-encoded sequences, because core does, and a
bug on this site depended on it. A stub that is kinder than WordPress turns a
passing test into a lie.

`Kivun_Test_State::reset()` in `setUp()` keeps one test's options out of the
next.
