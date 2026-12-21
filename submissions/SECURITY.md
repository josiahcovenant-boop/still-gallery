# Still: security checklist

## Built into the code
- Uploads are checked by their real contents; only pictures and audio are accepted and nothing uploaded can run.
- Rate limits: 80 pictures/hour per access code holder; 6 wrong codes per 15 minutes per connection; 8 login tries per 15 minutes per connection and 40 per hour overall.
- Failed logins are written to `data/security.log` (never the password). Check it now and then.
- Admin session: HttpOnly, SameSite=Strict, secure on https, logs out after 2 hours idle (12 hours at most).
- Admin changes are refused if they come from another website.
- `.htaccess`: forces https, adds browser security headers and a content security policy on the HTML pages, blocks `config.php`, and the `data/` and `uploads/` folders are locked down.
- Access codes: the artist form needs a code the owner creates per client (admin page, "Access codes"). Codes can be turned off or deleted at any time.
- Emails are never in the public feed. Nothing is public until approved.

- The website inquiry form (`api.php?a=inquire`) is public, so it has a hidden trap field for bots and a limit of 5 messages per hour per visitor. Messages are only readable on the password-protected review page.

## Do these in your accounts (the code cannot do them)
1. Two-factor login on GitHub, Hostinger and your email. Keep Codex's access to the one repo and rotate its token if it was ever pasted anywhere.
2. A long unique admin password in `config.php`. Never commit `config.php`.
3. Hostinger: turn on free SSL and "Force HTTPS" for the whole site (hPanel > Security > SSL).
4. Hostinger: turn on automatic backups. `data/` and `uploads/` exist only on the server.
5. Optional: put the site behind Cloudflare (free) for bot filtering.
6. Add your contact email to `privacy.html` if you want it spelled out.
7. Delete declined submissions now and then.
