/* Still: artist submissions.
   Public form (/) -> saved as "pending" -> you review at /admin -> approved works appear in the gallery
   through GET /api/works. Nothing is shown in the gallery until you approve it and give it a painting slot. */
'use strict';
const express = require('express');
const multer = require('multer');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const PORT = process.env.PORT || 3000;
const DATA_DIR = process.env.DATA_DIR || path.join(__dirname, 'data');
const UPLOAD_DIR = path.join(DATA_DIR, 'uploads');
const DB_FILE = path.join(DATA_DIR, 'submissions.json');
const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || '';
const SECRET = process.env.SESSION_SECRET || crypto.randomBytes(32).toString('hex');
const MAX_IMAGE = 15 * 1024 * 1024;
const MAX_AUDIO = 12 * 1024 * 1024; /* about 2 minutes of normal-quality audio fits in far less */

fs.mkdirSync(UPLOAD_DIR, { recursive: true });
if (!ADMIN_PASSWORD) console.warn('ADMIN_PASSWORD is not set: the review page is locked until you set it (Replit: Secrets).');

/* ---------- tiny JSON store ---------- */
let db = { submissions: [] };
try { db = JSON.parse(fs.readFileSync(DB_FILE, 'utf8')); } catch (e) { /* first run */ }
let writing = Promise.resolve();
function save() {
  writing = writing.then(() => new Promise((res) => {
    const tmp = DB_FILE + '.tmp';
    fs.writeFile(tmp, JSON.stringify(db, null, 1), (err) => {
      if (err) { console.error('save failed', err); return res(); }
      fs.rename(tmp, DB_FILE, () => res());
    });
  }));
  return writing;
}

/* ---------- helpers ---------- */
const FIELDS = ['title', 'artist', 'born', 'year', 'medium', 'size', 'note', 'quote', 'bio', 'price'];
const LIMITS = { title: 120, artist: 120, born: 120, year: 20, medium: 160, size: 80, note: 2500, quote: 400, bio: 1500, price: 40 };
function clean(v, max) { return String(v == null ? '' : v).replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '').trim().slice(0, max); }
function sniffImage(buf) {
  if (buf.length < 12) return null;
  if (buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff) return 'jpg';
  if (buf.slice(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return 'png';
  if (buf.slice(0, 4).toString() === 'RIFF' && buf.slice(8, 12).toString() === 'WEBP') return 'webp';
  if (buf.slice(0, 3).toString() === 'GIF') return 'gif';
  return null;
}
function sniffAudio(buf) {
  if (buf.length < 12) return null;
  if (buf.slice(0, 3).toString() === 'ID3' || (buf[0] === 0xff && (buf[1] & 0xe0) === 0xe0)) return 'mp3';
  if (buf.slice(0, 4).toString() === 'OggS') return 'ogg';
  if (buf.slice(0, 4).equals(Buffer.from([0x1a, 0x45, 0xdf, 0xa3]))) return 'webm';
  if (buf.slice(4, 8).toString() === 'ftyp') return 'm4a';
  if (buf.slice(0, 4).toString() === 'RIFF' && buf.slice(8, 12).toString() === 'WAVE') return 'wav';
  return null;
}
const AUDIO_TYPE = { mp3: 'audio/mpeg', ogg: 'audio/ogg', webm: 'audio/webm', m4a: 'audio/mp4', wav: 'audio/wav' };
const IMAGE_TYPE = { jpg: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif' };
function id() { return crypto.randomBytes(9).toString('hex'); }
function rm(name) { if (name) fs.unlink(path.join(UPLOAD_DIR, path.basename(name)), () => {}); }

/* very small in-memory rate limit */
const hits = new Map();
function limited(key, max, ms) {
  const now = Date.now(), arr = (hits.get(key) || []).filter((t) => now - t < ms);
  arr.push(now); hits.set(key, arr);
  return arr.length > max;
}

/* ---------- admin session (signed cookie) ---------- */
function sign(v) { return crypto.createHmac('sha256', SECRET).update(v).digest('hex'); }
function makeToken() { const exp = String(Date.now() + 12 * 3600 * 1000); return exp + '.' + sign(exp); }
function validToken(t) {
  if (!t) return false;
  const [exp, sig] = String(t).split('.');
  if (!exp || !sig || Number(exp) < Date.now()) return false;
  const good = Buffer.from(sign(exp)), got = Buffer.from(sig);
  return good.length === got.length && crypto.timingSafeEqual(good, got);
}
function cookie(req, name) {
  const m = (req.headers.cookie || '').split(/;\s*/).find((c) => c.startsWith(name + '='));
  return m ? decodeURIComponent(m.slice(name.length + 1)) : '';
}
function requireAdmin(req, res, next) {
  if (ADMIN_PASSWORD && validToken(cookie(req, 'still_admin'))) return next();
  res.status(401).json({ error: 'Please log in.' });
}

/* ---------- app ---------- */
const app = express();
app.set('trust proxy', 1);
app.disable('x-powered-by');
app.use((req, res, next) => { res.set('X-Content-Type-Options', 'nosniff'); next(); });
app.use(express.json({ limit: '100kb' }));

const upload = multer({
  storage: multer.memoryStorage(),
  limits: { fileSize: MAX_IMAGE, files: 2, fields: 30, fieldSize: 20 * 1024 },
});

/* Public: the gallery reads approved works from here. No emails, no private notes. */
function publicWork(s) {
  const w = { slot: s.slot, id: s.id, imageUrl: '/uploads/' + s.image, clipUrl: s.audio ? '/uploads/' + s.audio : '' };
  FIELDS.forEach((f) => { w[f] = s[f] || ''; });
  return w;
}
app.get('/api/works', (req, res) => {
  res.set({ 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'public, max-age=60' });
  res.json({ works: db.submissions.filter((s) => s.status === 'approved' && s.slot !== null && s.slot !== undefined).map(publicWork) });
});
app.use('/uploads', (req, res, next) => {
  res.set({ 'Access-Control-Allow-Origin': '*', 'Cross-Origin-Resource-Policy': 'cross-origin', 'Cache-Control': 'public, max-age=86400' });
  next();
}, express.static(UPLOAD_DIR, { index: false, dotfiles: 'deny', setHeaders(res, p) {
  const ext = path.extname(p).slice(1);
  const type = IMAGE_TYPE[ext] || AUDIO_TYPE[ext];
  if (type) res.type(type);
} }));

/* Public: artist submits a work. */
app.post('/api/submit', (req, res, next) => {
  if (limited('sub:' + req.ip, 8, 3600 * 1000)) return res.status(429).json({ error: 'Too many submissions from this connection. Please try again later.' });
  next();
}, upload.fields([{ name: 'image', maxCount: 1 }, { name: 'audio', maxCount: 1 }]), async (req, res) => {
  try {
    const b = req.body || {};
    if (b.website) return res.json({ ok: true }); /* honeypot: bots fill this in, people never see it */
    const img = req.files && req.files.image && req.files.image[0];
    const aud = req.files && req.files.audio && req.files.audio[0];
    const email = clean(b.email, 200);
    if (!img) return res.status(400).json({ error: 'Please add a picture of the work.' });
    if (!clean(b.title, 120)) return res.status(400).json({ error: 'Please add a title.' });
    if (!clean(b.artist, 120)) return res.status(400).json({ error: 'Please add your name.' });
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return res.status(400).json({ error: 'Please add an email so we can reach you.' });
    if (b.permission !== 'yes') return res.status(400).json({ error: 'Please tick the box to confirm you may show this work.' });
    const iext = sniffImage(img.buffer);
    if (!iext) return res.status(400).json({ error: 'The picture must be a JPG, PNG, WebP or GIF file.' });
    let aext = null;
    if (aud && aud.size) {
      if (aud.size > MAX_AUDIO) return res.status(400).json({ error: 'The audio clip is too large. Keep it to 2 minutes.' });
      aext = sniffAudio(aud.buffer);
      if (!aext) return res.status(400).json({ error: 'The audio must be an MP3, M4A, WAV, OGG or WebM file.' });
    }
    const sid = id();
    const imageName = sid + '-img.' + iext;
    await fs.promises.writeFile(path.join(UPLOAD_DIR, imageName), img.buffer);
    let audioName = '';
    if (aext) { audioName = sid + '-clip.' + aext; await fs.promises.writeFile(path.join(UPLOAD_DIR, audioName), aud.buffer); }
    const rec = { id: sid, status: 'pending', slot: null, created: new Date().toISOString(), email, image: imageName, audio: audioName };
    FIELDS.forEach((f) => { rec[f] = clean(b[f], LIMITS[f]); });
    db.submissions.unshift(rec);
    await save();
    res.json({ ok: true });
  } catch (e) {
    console.error(e);
    res.status(500).json({ error: 'Something went wrong on our side. Please try again.' });
  }
});
app.use((err, req, res, next) => {
  if (err && err.code === 'LIMIT_FILE_SIZE') return res.status(400).json({ error: 'That file is too large. Pictures can be up to 15 MB.' });
  if (err && err.name === 'MulterError') return res.status(400).json({ error: 'The upload could not be read. Please try again.' });
  console.error(err);
  res.status(500).json({ error: 'Something went wrong. Please try again.' });
});

/* Admin */
app.post('/api/admin/login', (req, res) => {
  if (limited('login:' + req.ip, 8, 15 * 60 * 1000)) return res.status(429).json({ error: 'Too many tries. Wait a few minutes.' });
  const pw = String((req.body && req.body.password) || '');
  const a = crypto.createHash('sha256').update(pw).digest(), b = crypto.createHash('sha256').update(ADMIN_PASSWORD).digest();
  if (!ADMIN_PASSWORD || !crypto.timingSafeEqual(a, b)) return res.status(401).json({ error: 'That password is not right.' });
  res.set('Set-Cookie', 'still_admin=' + encodeURIComponent(makeToken()) + '; HttpOnly; SameSite=Strict; Path=/; Max-Age=43200' + (req.secure ? '; Secure' : ''));
  res.json({ ok: true });
});
app.post('/api/admin/logout', (req, res) => {
  res.set('Set-Cookie', 'still_admin=; HttpOnly; SameSite=Strict; Path=/; Max-Age=0');
  res.json({ ok: true });
});
app.get('/api/admin/me', requireAdmin, (req, res) => res.json({ ok: true }));
app.get('/api/admin/submissions', requireAdmin, (req, res) => res.json({ submissions: db.submissions }));
app.patch('/api/admin/submissions/:id', requireAdmin, async (req, res) => {
  const s = db.submissions.find((x) => x.id === req.params.id);
  if (!s) return res.status(404).json({ error: 'Not found.' });
  const b = req.body || {};
  FIELDS.forEach((f) => { if (b[f] !== undefined) s[f] = clean(b[f], LIMITS[f]); });
  if (b.slot !== undefined) {
    const n = b.slot === null || b.slot === '' ? null : Number(b.slot);
    if (n !== null && !Number.isInteger(n)) return res.status(400).json({ error: 'Pick a painting slot.' });
    s.slot = n;
  }
  if (b.status !== undefined) {
    if (!['pending', 'approved', 'rejected'].includes(b.status)) return res.status(400).json({ error: 'Bad status.' });
    if (b.status === 'approved') {
      if (s.slot === null || s.slot === undefined) return res.status(400).json({ error: 'Pick which painting this replaces before approving.' });
      /* one work per slot: whatever was approved there before goes back to pending */
      db.submissions.forEach((o) => { if (o !== s && o.status === 'approved' && o.slot === s.slot) o.status = 'pending'; });
    }
    s.status = b.status;
  }
  await save();
  res.json({ ok: true, submission: s });
});
app.delete('/api/admin/submissions/:id', requireAdmin, async (req, res) => {
  const i = db.submissions.findIndex((x) => x.id === req.params.id);
  if (i < 0) return res.status(404).json({ error: 'Not found.' });
  const [s] = db.submissions.splice(i, 1);
  rm(s.image); rm(s.audio);
  await save();
  res.json({ ok: true });
});

/* Pages */
app.use(express.static(path.join(__dirname, 'public'), { extensions: ['html'], index: 'index.html' }));
app.get('/healthz', (req, res) => res.send('ok'));

app.listen(PORT, '0.0.0.0', () => console.log('Still submissions running on port ' + PORT));
