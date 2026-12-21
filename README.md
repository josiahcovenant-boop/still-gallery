# Still

A walkable 3D museum for the memories people share, plus the website around it.

## What is in this repo

| Path | What it is |
|---|---|
| `index.html` | The website (landing page). A film of the gallery plays as you scroll. Create a Gallery and Contact Still open a short inquiry form. |
| `still-walk.mp4`, `site-*.jpg`, `og-image.jpg` | Pictures and the walk-through film used by the landing page and link previews. |
| `gallery.html` | The 3D gallery itself (Three.js, one file). |
| `music/` | Background music for the gallery. |
| `submissions/` | PHP app: the artist submission form, access codes, the website inquiry form, and the password-protected review page (`admin.html`). |
| `SECURITY.md` | What protects the site and what to do on Hostinger. |

Everything is plain files and PHP, so it runs on Hostinger with nothing to build.

## Rules for this project

- Claude builds and commits to GitHub; Codex deploys `main` to Hostinger.
- Never commit `submissions/config.php` (admin password). Never overwrite or delete `submissions/data/` or `submissions/uploads/` on the server.
- Server code is PHP, not Node.
