# Things to watch in the usability exercise

Points raised while building Phase 3 that only watching Cornelia use the
studio can settle. They add to the exercise in section 14 of the
[Phase 3 plan](plans/phase-3-studio-and-catalog.md). Each is something to
observe, not a question to ask her. Nothing here is decided.

## Words used for signing in

The words below were chosen in a plain-language review on 5 December 2026
and are used the same way on every screen and in every email.

| Word                                | Means                                                                 | If it does not work for her               |
| ----------------------------------- | --------------------------------------------------------------------- | ----------------------------------------- |
| Second step (for signing in)        | A passkey, or a code from an authenticator app                        | "Extra check", "second check"             |
| Passkey                             | Her computer confirms it is her with her fingerprint, face or its PIN |                                           |
| Authenticator app, code             | An app on her phone that shows a new 6-digit code every 30 seconds    |                                           |
| Recovery codes                      | Spare codes for the day she cannot use her phone; each works once     |                                           |
| Trust this device                   | No code is asked on this computer for 90 days; the password still is  | "This computer", "Remember this computer" |
| Set-up link                         | The emailed link for finishing how she signs in                       |                                           |
| Turn off, turn back on (an account) | What the code calls disable and enable                                | "Pause", "Stop access"                    |
| The person who looks after the site | The owner                                                             | The owner's name                          |
| Confirm it's you                    | Being asked for her password again before a change to her account     |                                           |

## Signing in and setting up

1. Does she understand "second step for signing in" without help, and
   which one does she choose?
2. Does she take "passkey" for something to carry or remember? Does she do
   what the Windows window asks? That window is not ours to word.
3. While the Windows window is open, is "Waiting for your passkey…" clear,
   whether the window is in front of the browser or behind it?
4. With the authenticator app: does she install one unaided, find "enter a
   set-up key" if the camera fails, and cope when the code changes while
   she types?
5. Recovery codes: does she print them or write them down? Does she see
   that copying them alone is not safe keeping?
6. "Trust this device for 90 days": is "device" clear, and does she tick it
   on her own laptop?
7. Choosing a password on staging, where the rules are the strict
   production ones (12 or more characters, capitals, a number, a sign, not
   a known stolen password): is the hint enough? After a refusal both
   boxes are emptied and one rule is shown at a time; watch for
   frustration.
8. Does "Confirm it's you" surprise her when it interrupts a change?
9. Can she find "I can't use my phone. Use a recovery code instead" when
   she needs it?
10. Does she know who "the person who looks after the site" is?
11. Times in emails and on the invitation page are in UTC, with the zone
    named. Does that confuse or alarm her?
12. Emails greet her by full name. Does that read oddly?
13. Does she recognise the site's name at the top of the sign-in pages as
    the way back to the public site?

## Editing

14. When a save is refused because she was signed out, does signing in
    again in a new tab make sense, and does she come back to the first tab
    (`D-091`)? If her browser blocks the new tab, does she use the link?
15. The editor toolbar on a phone is four rows tall. Does it get in her
    way (`D-108`)?
16. If she ever sees "That may not have been saved", does she know to
    press Save again?

## For the staging and usability review

Kept on record at the owner's direction (5 December 2026). Not to be built
as part of closing checkpoint 4.

- **Recovery for a person who uses only a passkey.** She has no recovery
  codes; today the only way back is the owner's reset.
- **Passwords.** The owner prefers memorable, sufficiently long
  passphrases to composition rules. Production currently demands 12 or
  more characters with capitals, a number and a sign. To be reconsidered
  before she chooses her password on staging.
- **Time zones in emails.** Times are given in UTC; they should read in
  her own time.
- **Words and onboarding.** The glossary above and the order of the first
  sign-in are to be judged by watching her.

## Would need more than new words

Recorded, not built.

- A person who uses only a passkey has no recovery codes; the only way
  back is the owner's reset.
- ~~The "too many tries" and "page open too long" answers still appear on
  the framework's own error page, with our words as its title.~~ Since
  11 December 2026 they are said in the site's own notice or page
  (`AU-02`, [plans/final-refinement.md](plans/final-refinement.md)).
- ~~The page shown when the studio was busy is plain and unstyled.~~ It
  now wears the same plain themed layout as the other problem pages.
- The code screen has no way back to signing in with a passkey.
- On the sign-in page, error messages are not tied to their fields for
  screen readers.
