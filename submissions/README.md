# Still: artist uploads

Artists send a picture (and optionally a 2-minute voice clip) through a simple form. You review each one,
choose which painting it replaces, and press **Approve and hang**. A painting with no approved upload keeps
the default image and text that are built into the gallery.

- `/`  the artist form (works on phones, can record audio in the browser)
- `/admin`  your review page (password protected)
- `/api/works`  what the gallery reads (approved works only, no emails)

## Put it online (Replit)

1. Create a new Replit (Node.js) and upload this `submissions` folder as its contents.
2. In **Secrets** add `ADMIN_PASSWORD` (your password for `/admin`). Optionally add `SESSION_SECRET` (any long random text).
3. Run `npm install` then `npm start`. For a permanent link use **Deploy** with a type that keeps its files
   (Reserved VM). Autoscale deployments do not keep uploaded files between restarts.
4. Open the address Replit gives you. `/` is the form, `/admin` is your review page.

Uploaded files and the list live in the `data` folder (`DATA_DIR` to change it). Back it up now and then.

## Connect the gallery

In `index.html` set `var WORKS_API = 'https://your-app-address';` (no slash at the end), then publish the page
on your own website. The gallery fetches approved works when it opens.

The Claude preview/artifact link cannot load outside pictures (its browser rules block other websites), so
uploads only appear on the page hosted on your own site.

## Rules built in

- Pictures: JPG, PNG, WebP or GIF up to 15 MB (big phone photos are shrunk before sending).
- Audio: up to 2 minutes (the form checks the length), MP3, M4A, WAV, OGG or WebM.
- Nothing is public until approved. One approved work per painting slot; approving a new one sends the old one back to "new".
- Spam protection: hidden trap field, limit of 8 submissions per hour per connection, login attempt limit.
