{{--
    The dress of every email the site sends (config/mail.php names this
    theme). It is Laravel's own mail stylesheet with the site's colours in
    place of its greys, her name set as it is on the site, and no shadow.

    An email cannot use the site's tokens: mail programs do not read CSS
    variables, and these rules are written into each element's style
    attribute before sending. So the colours are written once, in
    App\Notifications\MailDress, beside the names of the tokens they were
    taken from, and used from there. No colour is written in this file.
--}}
@php($dress = \App\Notifications\MailDress::class)
/* Base */

body,
body *:not(html):not(style):not(br):not(tr):not(code) {
    box-sizing: border-box;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif,
        'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol';
    position: relative;
}

body {
    -webkit-text-size-adjust: none;
    background-color: {{ $dress::PAPER }};
    color: {{ $dress::INK }};
    height: 100%;
    line-height: 1.4;
    margin: 0;
    padding: 0;
    width: 100% !important;
}

p,
ul,
ol,
blockquote {
    line-height: 1.4;
    text-align: start;
}

a {
    color: {{ $dress::LINK }};
}

a img {
    border: none;
}

/* Typography */

h1 {
    color: {{ $dress::INK }};
    font-size: 18px;
    font-weight: bold;
    margin-top: 0;
    text-align: start;
}

h2 {
    font-size: 16px;
    font-weight: bold;
    margin-top: 0;
    text-align: start;
}

h3 {
    font-size: 14px;
    font-weight: bold;
    margin-top: 0;
    text-align: left;
}

p {
    font-size: 16px;
    line-height: 1.5em;
    margin-top: 0;
    text-align: left;
}

p.sub {
    font-size: 12px;
}

img {
    max-width: 100%;
}

/* Layout */

.wrapper {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    background-color: {{ $dress::PAPER }};
    margin: 0;
    padding: 0;
    width: 100%;
}

.content {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 0;
    padding: 0;
    width: 100%;
}

/* Header */

.header {
    padding: 25px 0;
    text-align: center;
}

/* Her name, as on the site's own header. An email cannot bring the
   site's typeface with it, so this is the serif the default theme itself
   falls back to (--heading-font) and every mail program has. */
.header a {
    color: {{ $dress::INK }};
    font-family: Georgia, 'Times New Roman', Times, serif;
    font-size: 24px;
    font-weight: normal;
    letter-spacing: 0.02em;
    text-decoration: none;
}

/* Logo */

.logo {
    height: 75px;
    margin-top: 15px;
    margin-bottom: 10px;
    max-height: 75px;
    width: 75px;
}

/* Body */

.body {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    background-color: {{ $dress::PAPER }};
    border-bottom: 1px solid {{ $dress::PAPER }};
    border-top: 1px solid {{ $dress::PAPER }};
    margin: 0;
    padding: 0;
    width: 100%;
}

.inner-body {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 570px;
    background-color: {{ $dress::CARD }};
    border-color: {{ $dress::LINE }};
    border-radius: 4px;
    border-style: solid;
    border-width: 1px;
    margin: 0 auto;
    padding: 0;
    width: 570px;
}

.inner-body a {
    word-break: break-all;
}

/* Subcopy */

.subcopy {
    border-top: 1px solid {{ $dress::LINE }};
    margin-top: 25px;
    padding-top: 25px;
}

.subcopy p {
    font-size: 14px;
}

/* Footer */

.footer {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 570px;
    margin: 0 auto;
    padding: 0;
    text-align: center;
    width: 570px;
}

.footer p {
    color: {{ $dress::QUIET_INK }};
    font-size: 13px;
    line-height: 1.6;
    text-align: center;
}

.footer a {
    color: {{ $dress::QUIET_INK }};
    text-decoration: underline;
}

/* Tables */

.table table {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 30px auto;
    width: 100%;
}

.table th {
    border-bottom: 1px solid {{ $dress::LINE }};
    margin: 0;
    padding-bottom: 8px;
}

.table td {
    color: {{ $dress::INK }};
    font-size: 15px;
    line-height: 18px;
    margin: 0;
    padding: 10px 0;
}

.content-cell {
    max-width: 100vw;
    padding: 32px;
}

/* Buttons */

.action {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 30px auto;
    padding: 0;
    text-align: center;
    width: 100%;
    float: unset;
}

.button {
    -webkit-text-size-adjust: none;
    border-radius: 4px;
    color: {{ $dress::BUTTON_INK }};
    display: inline-block;
    overflow: hidden;
    text-decoration: none;
}

/* One colour of button, whatever the level: the site's own. */
.button-blue,
.button-primary,
.button-green,
.button-success,
.button-red,
.button-error {
    background-color: {{ $dress::BUTTON }};
    border-bottom: 8px solid {{ $dress::BUTTON }};
    border-left: 18px solid {{ $dress::BUTTON }};
    border-right: 18px solid {{ $dress::BUTTON }};
    border-top: 8px solid {{ $dress::BUTTON }};
}

/* Panels */

.panel {
    border-left: {{ $dress::BUTTON }} solid 4px;
    margin: 21px 0;
}

.panel-content {
    background-color: {{ $dress::PAPER }};
    color: {{ $dress::INK }};
    padding: 16px;
}

.panel-content p {
    color: {{ $dress::INK }};
}

.panel-item {
    padding: 0;
}

.panel-item p:last-of-type {
    margin-bottom: 0;
    padding-bottom: 0;
}

/* Utilities */

.break-all {
    word-break: break-all;
}
