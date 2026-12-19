# Still: artist uploads (PHP, works on normal Hostinger hosting)

Artists send a picture (and optionally a 2-minute voice clip) through a simple form. You review each one,
choose which painting it replaces, and press **Approve and hang**. A painting with no approved upload keeps
the default image and text that are built into the gallery.

| Page | What it is |
|---|---|
| `yourdomain.com/submissions/` | the artist form (works on phones, can record audio in the browser) |
| `yourdomain.com/submissions/admin.html` | your review page (password protected) |
| `yourdomain.com/submissions/api.php?a=works` | what the gallery reads (approved works only, no emails) |

## Put it on Hostinger

1. In hPanel open **File Manager** and go to `public_html`.
2. Create a folder called `submissions` and upload everything from this repo's `submissions` folder into it
   (`api.php`, `index.html`, `admin.html`, `slots.json`, `config.sample.php`, `.htaccess`, `.user.ini`, and the `data` and `uploads` folders).
   Turn on "show hidden files" so the `.htaccess` files go up too.
3. Rename `config.sample.php` to `config.php`, open it, and change `change-this-password` to your own password.
4. Open `yourdomain.com/submissions/` to see the form, and `yourdomain.com/submissions/admin.html` to log in.
5. Upload the gallery's `index.html` (from the top of this repo) to `public_html` (or any folder you like), after setting
   `var WORKS_API = 'https://yourdomain.com/submissions';` near the top of it. No slash at the end.

Uploaded pictures and the list of submissions live in `uploads` and `data` inside the `submissions` folder.
Back those two folders up now and then (File Manager > Compress > download).

If you move the gallery to a different domain from the submissions folder, it still works: the feed and the files allow it.

## Rules built in

- Pictures: JPG, PNG, WebP or GIF up to 15 MB (big phone photos are shrunk before sending).
- Audio: up to 2 minutes (the form checks the length), MP3, M4A, WAV, OGG or WebM.
- Nothing is public until approved. One approved work per painting slot; approving a new one sends the old one back to "new".
- Spam protection: hidden trap field, a limit of 8 submissions per hour per connection, a login attempt limit.
- `data` and `uploads` have their own `.htaccess` so the list cannot be downloaded and nothing uploaded can run as code.
