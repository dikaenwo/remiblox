import express from "express";
import {
    default as makeWASocket,
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
    fetchLatestWaWebVersion,
    Browsers,
} from "@whiskeysockets/baileys";
import dotenv from "dotenv";
import crypto from "crypto";
import fs from "fs";
import path from "path";
import { fileURLToPath } from "url";
import QRCode from "qrcode";
import pino from "pino";

dotenv.config();

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const HOST = process.env.HOST || "127.0.0.1";
const PORT = Number(process.env.PORT || 3004);
const BOT_SECRET = (process.env.WA_BOT_SECRET || "").trim();
const SITE_URL = (process.env.SITE_URL || "https://remiblox.store").replace(/\/+$/, "");
const AUTH_FOLDER = path.join(__dirname, "auth_info_baileys");
const CONFIG_FILE = path.join(__dirname, "bot_config.json");

const baileysLogger = pino({ level: "silent" });

function loadAdminWaList() {
    const envList = (process.env.ADMIN_WA || "6285705837605")
        .split(",")
        .map((n) => n.trim())
        .filter(Boolean);
    try {
        if (fs.existsSync(CONFIG_FILE)) {
            const parsed = JSON.parse(fs.readFileSync(CONFIG_FILE, "utf8"));
            if (Array.isArray(parsed?.adminWaList) && parsed.adminWaList.length > 0) {
                return parsed.adminWaList.map((n) => String(n).trim()).filter(Boolean);
            }
        }
    } catch {
        // fallback to env
    }
    return envList;
}

let adminWaList = loadAdminWaList();

function saveAdminWaList(list) {
    adminWaList = list;
    try {
        fs.writeFileSync(CONFIG_FILE, JSON.stringify({ adminWaList: list }, null, 2), "utf8");
    } catch (e) {
        console.warn("⚠️ Gagal simpan bot_config.json:", e.message);
    }
}

const app = express();
app.use(express.json({ limit: "5mb" }));

// Shared-secret loopback authentication middleware (timing-safe)
app.use((req, res, next) => {
    if (req.path === "/health") return next();
    if (!BOT_SECRET) return next();
    const provided = String(req.get("X-Bot-Secret") || "");
    const expectedBuf = Buffer.from(BOT_SECRET, "utf8");
    const providedBuf = Buffer.from(provided, "utf8");
    if (expectedBuf.length !== providedBuf.length || !crypto.timingSafeEqual(expectedBuf, providedBuf)) {
        return res.status(401).json({ ok: false, error: "Unauthorized" });
    }
    return next();
});

// ═══════════════════════════════════════════════════════════════════
// Connection State & Anti-Disconnect Watchdog
// ═══════════════════════════════════════════════════════════════════
let sock = null;
let isConnected = false;
let isConnecting = false;
let currentQR = null;
let currentQrDataUrl = null;
let qrUpdatedAt = null;
let pairingInProgress = false;
let connectedPhone = null;
let connectedName = null;
let connectedSince = null;
let activeWaVersion = null;
let lastDisconnectCode = null;
let lastDisconnectReason = null;
let lastActivityTime = 0;
let retryCount = 0;
let badMacCount = 0;
let badSessionCount = 0;
let reconnectTimer = null;
let healthCheckTimer = null;

const BAD_MAC_THRESHOLD = 6;
const BAD_SESSION_THRESHOLD = 6;
const HEALTH_CHECK_INTERVAL_MS = 2 * 60 * 1000; // Active watchdog every 2 minutes
const IDLE_HEARTBEAT_MS = 8 * 60 * 1000;        // Lightweight presence ping if idle > 8 minutes

// Reliable Outbox Queue (prevents losing order notifications during a brief reconnect)
const pendingOutbox = [];
const MAX_OUTBOX = 60;
const OUTBOX_TTL_MS = 10 * 60 * 1000;

// Recent delivery log (last 20 notifications for /admin observability)
const recentLogs = [];
function pushLog(type, target, status, detail = "") {
    recentLogs.unshift({
        time: new Date().toISOString(),
        type,
        target,
        status,
        detail: String(detail || "").slice(0, 160),
    });
    if (recentLogs.length > 25) recentLogs.length = 25;
}

// Cache resolved working JID/LID per phone number (6h TTL)
const resolvedJidCache = new Map();
const JID_CACHE_TTL_MS = 6 * 60 * 60 * 1000;

function timestampWita() {
    return new Date().toLocaleString("id-ID", { timeZone: "Asia/Makassar" }) + " WITA";
}

function formatIDR(amount) {
    return "Rp " + Math.round(Number(amount || 0)).toLocaleString("id-ID");
}

function formatNum(amount) {
    return Math.round(Number(amount || 0)).toLocaleString("id-ID");
}

function normalizeWaDigits(number) {
    const raw = String(number || "").trim();
    const hasPlus = raw.startsWith("+");
    let wa = raw.replace(/\D/g, "");
    if (!wa) return "";
    if (wa.startsWith("00")) {
        wa = wa.slice(2);
    } else if (!hasPlus && wa.startsWith("0")) {
        wa = "62" + wa.slice(1);
    } else if (!hasPlus && wa.startsWith("8") && wa.length >= 9 && wa.length <= 13) {
        wa = "62" + wa;
    }
    if (wa.startsWith("620")) wa = "62" + wa.slice(3);
    else if (wa.startsWith("600")) wa = "60" + wa.slice(3);
    return wa;
}

function formatJid(number) {
    return normalizeWaDigits(number) + "@s.whatsapp.net";
}

function ensureAuthFolder() {
    try {
        if (!fs.existsSync(AUTH_FOLDER)) {
            fs.mkdirSync(AUTH_FOLDER, { recursive: true, mode: 0o755 });
        }
        const probe = path.join(AUTH_FOLDER, ".write-check");
        fs.writeFileSync(probe, "ok");
        fs.unlinkSync(probe);
        return true;
    } catch (e) {
        console.error("⚠️ Auth folder permission issue:", e.message);
        return false;
    }
}

function hasPairedCreds() {
    try {
        const credsPath = path.join(AUTH_FOLDER, "creds.json");
        if (!fs.existsSync(credsPath)) return false;
        const parsed = JSON.parse(fs.readFileSync(credsPath, "utf8"));
        return Boolean(parsed?.registered || parsed?.me?.id);
    } catch {
        return false;
    }
}

function clearSession() {
    resolvedJidCache.clear();
    connectedPhone = null;
    connectedName = null;
    connectedSince = null;
    try {
        if (!fs.existsSync(AUTH_FOLDER)) return;
        const files = fs.readdirSync(AUTH_FOLDER);
        for (const file of files) {
            const full = path.join(AUTH_FOLDER, file);
            try {
                fs.rmSync(full, { recursive: true, force: true });
            } catch (e) {
                console.warn(`⚠️ Gagal hapus ${file}:`, e.message);
            }
        }
        console.log(`🗑️ Session cleared (${files.length} files).`);
    } catch (e) {
        console.error("⚠️ Error clearing session:", e.message);
    }
}

async function resolveLatestWaVersion() {
    try {
        const live = await fetchLatestWaWebVersion({});
        if (live?.version && Array.isArray(live.version) && live.isLatest !== false) {
            return live.version;
        }
    } catch (e) {
        console.warn("⚠️ fetchLatestWaWebVersion gagal:", e.message);
    }
    try {
        const fb = await fetchLatestBaileysVersion();
        if (fb?.version && Array.isArray(fb.version)) {
            return fb.version;
        }
    } catch (e) {
        console.warn("⚠️ fetchLatestBaileysVersion gagal:", e.message);
    }
    return [2, 3000, 1020608496];
}

function isSocketAlive(ws) {
    if (!ws) return false;
    if (typeof ws.isOpen === "boolean") {
        return ws.isOpen || ws.isConnecting === true;
    }
    const rawState = ws.socket?.readyState ?? ws.readyState;
    if (typeof rawState === "number") {
        return rawState === 1 || rawState === 0;
    }
    return true;
}

function teardownSocket() {
    if (!sock) return;
    try {
        sock.ev.removeAllListeners("connection.update");
        sock.ev.removeAllListeners("creds.update");
        sock.ev.removeAllListeners("messages.upsert");
        try { sock.ws?.close(); } catch {}
    } catch {}
    sock = null;
}

function stopHealthCheck() {
    if (healthCheckTimer) {
        clearInterval(healthCheckTimer);
        healthCheckTimer = null;
    }
}

function startHealthCheck() {
    stopHealthCheck();
    healthCheckTimer = setInterval(async () => {
        if (!isConnected || !sock) return;
        try {
            if (!isSocketAlive(sock.ws)) {
                console.log("⚠️ Watchdog: WebSocket mati diam-diam, reconnecting...");
                scheduleReconnect(2000, "watchdog_ws_dead");
                return;
            }
            // Active heartbeat on long idle connections to detect half-open TCP drops early
            if (Date.now() - lastActivityTime > IDLE_HEARTBEAT_MS) {
                await Promise.race([
                    sock.sendPresenceUpdate("unavailable"),
                    new Promise((_, rej) => setTimeout(() => rej(new Error("heartbeat_timeout")), 10000)),
                ]);
                lastActivityTime = Date.now();
            }
        } catch (e) {
            console.warn("⚠️ Watchdog heartbeat gagal:", e.message);
            if (String(e.message).includes("heartbeat_timeout") || !isSocketAlive(sock?.ws)) {
                scheduleReconnect(3000, "watchdog_heartbeat_timeout");
            }
        }
    }, HEALTH_CHECK_INTERVAL_MS);
}

function scheduleReconnect(delayMs, reason) {
    if (reconnectTimer) {
        clearTimeout(reconnectTimer);
        reconnectTimer = null;
    }
    isConnected = false;
    stopHealthCheck();
    teardownSocket();
    isConnecting = false;
    console.log(`🔄 Jadwal reconnect dalam ${Math.round(delayMs / 1000)}s (alasan: ${reason})`);
    reconnectTimer = setTimeout(() => {
        reconnectTimer = null;
        void connectWhatsApp();
    }, delayMs);
}

async function flushOutbox() {
    if (!isConnected || !sock || pendingOutbox.length === 0) return;
    const now = Date.now();
    console.log(`📤 Memproses ${pendingOutbox.length} pesan antrean outbox...`);
    while (pendingOutbox.length > 0 && isConnected && sock) {
        const job = pendingOutbox.shift();
        if (!job || now - job.enqueuedAt > OUTBOX_TTL_MS) continue;
        try {
            await sendToNumberDirect(job.number, job.content);
            pushLog(job.tag, job.number, "sent", "Terkirim dari antrean auto-retry");
        } catch (err) {
            job.attempts = (job.attempts || 0) + 1;
            if (job.attempts < 3 && !isConnected) {
                pendingOutbox.unshift(job);
                break;
            }
            pushLog(job.tag, job.number, "failed", err.message);
        }
        await new Promise((r) => setTimeout(r, 450));
    }
}

async function connectWhatsApp(options = {}) {
    const forPairingCode = Boolean(options?.forPairingCode);
    if (isConnecting && !forPairingCode) return;
    isConnecting = true;

    try {
        if (!ensureAuthFolder()) {
            isConnecting = false;
            scheduleReconnect(10000, "auth_folder_unwritable");
            return;
        }

        teardownSocket();
        currentQR = null;
        currentQrDataUrl = null;
        qrUpdatedAt = null;

        const { state, saveCreds } = await useMultiFileAuthState(AUTH_FOLDER);
        const version = await resolveLatestWaVersion();
        activeWaVersion = version.join(".");
        console.log(`📱 [REMIBLOX WA] Menghubungkan ke WhatsApp Web v${activeWaVersion} (${forPairingCode ? "pairing-code" : "qr"})...`);

        const socket = makeWASocket({
            auth: state,
            version,
            logger: baileysLogger,
            printQRInTerminal: false,
            browser: forPairingCode ? Browsers.ubuntu("Chrome") : ["REMIBLOX Bot", "Chrome", "120.0"],
            connectTimeoutMs: 30000,
            keepAliveIntervalMs: 20000,
            retryRequestDelayMs: 2000,
            defaultQueryTimeoutMs: 30000,
            generateHighQualityLinkPreview: false,
            syncFullHistory: false,
            markOnlineOnConnect: false,
        });

        sock = socket;
        isConnecting = false;

        socket.ev.on("messages.upsert", () => {
            lastActivityTime = Date.now();
            badMacCount = 0;
        });

        socket.ev.on("creds.update", async () => {
            try {
                await saveCreds();
            } catch (e) {
                console.error("⚠️ Gagal simpan creds:", e.message);
                ensureAuthFolder();
                try { await saveCreds(); } catch {}
            }
        });

        socket.ev.on("connection.update", async (update) => {
            // Ignore stale events from old socket instances
            if (socket !== sock) return;

            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                currentQR = qr;
                qrUpdatedAt = new Date().toISOString();
                try {
                    currentQrDataUrl = await QRCode.toDataURL(qr, {
                        width: 360,
                        margin: 2,
                        color: { dark: "#14110D", light: "#FFFFFF" },
                    });
                } catch {
                    currentQrDataUrl = null;
                }
                console.log("📱 QR Code baru tersedia di /admin → Bot WhatsApp");
            }

            if (connection === "open") {
                isConnected = true;
                pairingInProgress = false;
                retryCount = 0;
                badMacCount = 0;
                badSessionCount = 0;
                currentQR = null;
                currentQrDataUrl = null;
                qrUpdatedAt = null;
                lastDisconnectCode = null;
                lastDisconnectReason = null;
                lastActivityTime = Date.now();
                connectedSince = new Date().toISOString();
                connectedPhone = socket.user?.id ? socket.user.id.split(":")[0].split("@")[0] : null;
                connectedName = socket.user?.name || "REMIBLOX WA Bot";
                console.log(`✅ [REMIBLOX WA] Terkoneksi sebagai ${connectedName} (${connectedPhone || "-"})!`);
                startHealthCheck();
                void flushOutbox();
            }

            if (connection === "close") {
                isConnected = false;
                currentQR = null;
                currentQrDataUrl = null;
                qrUpdatedAt = null;
                stopHealthCheck();

                const statusCode =
                    lastDisconnect?.error?.output?.statusCode ??
                    lastDisconnect?.error?.statusCode ??
                    null;
                const errorMsg = lastDisconnect?.error?.message || "unknown";
                lastDisconnectCode = statusCode;
                lastDisconnectReason = errorMsg;

                console.log(`❌ [REMIBLOX WA] Terputus (code: ${statusCode}, msg: ${errorMsg})`);

                if (statusCode === DisconnectReason.loggedOut || statusCode === 401) {
                    console.log("🔑 Session logged out (401). Menghapus session & siapkan QR baru...");
                    pairingInProgress = false;
                    clearSession();
                    retryCount = 0;
                    scheduleReconnect(2500, "logged_out_401");
                } else if (statusCode === DisconnectReason.restartRequired || statusCode === 515) {
                    // Normal right after scanning QR / entering pairing code — reconnect immediately!
                    pairingInProgress = false;
                    retryCount = 0;
                    scheduleReconnect(1000, "restart_required_515");
                } else if (statusCode === 408 && !hasPairedCreds()) {
                    // QR expired before scan — refresh quickly without exponential backoff!
                    pairingInProgress = false;
                    retryCount = 0;
                    scheduleReconnect(2000, "qr_timeout_refresh");
                } else if (statusCode === DisconnectReason.connectionReplaced || statusCode === 440) {
                    retryCount++;
                    const delay = Math.min(15000 * retryCount, 60000);
                    scheduleReconnect(delay, "connection_replaced_440");
                } else if (statusCode === DisconnectReason.badSession || errorMsg.includes("Bad MAC")) {
                    badSessionCount++;
                    if (badSessionCount >= BAD_SESSION_THRESHOLD) {
                        console.log(`🔑 Bad session persisten (${badSessionCount}x). Reset session...`);
                        clearSession();
                        badSessionCount = 0;
                        retryCount = 0;
                        scheduleReconnect(3000, "persistent_bad_session");
                    } else {
                        const delay = Math.min(5000 * badSessionCount, 30000);
                        scheduleReconnect(delay, `transient_bad_session_${badSessionCount}`);
                    }
                } else if (statusCode === 405) {
                    retryCount++;
                    const delay = Math.min(6000 * retryCount, 60000);
                    scheduleReconnect(delay, "wa_version_405");
                } else {
                    retryCount++;
                    const base = Math.min(3000 * Math.pow(1.4, Math.min(retryCount - 1, 7)), 45000);
                    const jitter = Math.floor(Math.random() * 1500);
                    scheduleReconnect(base + jitter, `transient_${statusCode ?? "net"}`);
                }
            }
        });
    } catch (err) {
        isConnecting = false;
        console.error("❌ [REMIBLOX WA] Error connectWhatsApp:", err.message);
        if (String(err.message).includes("Bad MAC")) {
            badMacCount++;
            if (badMacCount >= BAD_MAC_THRESHOLD) {
                clearSession();
                badMacCount = 0;
                scheduleReconnect(4000, "connect_bad_mac");
                return;
            }
        }
        retryCount++;
        scheduleReconnect(Math.min(5000 * retryCount, 45000), "connect_exception");
    }
}

// Keep PM2 alive without crashing on stray Baileys crypto rejections
process.on("uncaughtException", (err) => {
    console.error("⚠️ Uncaught exception:", err?.message || err);
    if (String(err?.message || "").includes("Bad MAC")) {
        badMacCount++;
        if (badMacCount >= BAD_MAC_THRESHOLD) {
            clearSession();
            badMacCount = 0;
            scheduleReconnect(3000, "uncaught_bad_mac");
        }
    }
});

process.on("unhandledRejection", (err) => {
    const msg = err?.message || String(err);
    console.error("⚠️ Unhandled rejection:", msg);
    if (msg.includes("Bad MAC")) {
        badMacCount++;
        if (badMacCount >= BAD_MAC_THRESHOLD) {
            clearSession();
            badMacCount = 0;
            scheduleReconnect(3000, "rejection_bad_mac");
        }
    }
});

// ═══════════════════════════════════════════════════════════════════
// Robust Sender with @lid Fallback + Queue-on-Reconnect
// ═══════════════════════════════════════════════════════════════════
async function sendWithRetry(jid, content, maxRetries = 2) {
    for (let attempt = 0; attempt <= maxRetries; attempt++) {
        try {
            if (!isConnected || !sock) throw new Error("Bot WhatsApp sedang offline");
            const result = await sock.sendMessage(jid, content);
            lastActivityTime = Date.now();
            badMacCount = 0;
            return result;
        } catch (e) {
            const msg = String(e?.message || "");
            if (msg.includes("Bad MAC")) badMacCount++;
            if (msg.includes("bad-request") || attempt === maxRetries) throw e;
            await new Promise((r) => setTimeout(r, 1200 * (attempt + 1)));
        }
    }
}

async function sendToNumberDirect(rawNumber, content) {
    const cleanWa = normalizeWaDigits(rawNumber);
    if (cleanWa.length < 8) {
        const err = new Error("Nomor WhatsApp tidak valid");
        err.statusCode = 400;
        throw err;
    }

    const cached = resolvedJidCache.get(cleanWa);
    if (cached && Date.now() - cached.ts < JID_CACHE_TTL_MS) {
        try {
            return await sendWithRetry(cached.jid, content, 1);
        } catch (cachedErr) {
            resolvedJidCache.delete(cleanWa);
            if (!String(cachedErr?.message || "").includes("bad-request")) throw cachedErr;
        }
    }

    let targetJid = formatJid(cleanWa);
    let fallbackLid = null;

    try {
        const lookup = await sock.onWhatsApp(cleanWa);
        const info = Array.isArray(lookup) ? lookup[0] : null;
        if (info?.jid) targetJid = info.jid;
        if (info?.lid) fallbackLid = info.lid;
    } catch {
        // fallback to standard JID
    }

    try {
        const res = await sendWithRetry(targetJid, content, 1);
        resolvedJidCache.set(cleanWa, { jid: targetJid, ts: Date.now() });
        return res;
    } catch (primaryErr) {
        if (fallbackLid && fallbackLid !== targetJid && String(primaryErr?.message || "").includes("bad-request")) {
            const res = await sendWithRetry(fallbackLid, content, 1);
            resolvedJidCache.set(cleanWa, { jid: fallbackLid, ts: Date.now() });
            return res;
        }
        throw primaryErr;
    }
}

async function sendReliable(rawNumber, content, tag = "message") {
    const cleanWa = normalizeWaDigits(rawNumber);
    if (cleanWa.length < 8) return { sent: false, queued: false, error: "Nomor tidak valid" };

    if (!isConnected || !sock) {
        if (hasPairedCreds() && pendingOutbox.length < MAX_OUTBOX) {
            pendingOutbox.push({ number: cleanWa, content, tag, enqueuedAt: Date.now(), attempts: 0 });
            pushLog(tag, cleanWa, "queued", "Bot sedang reconnect, masuk antrean otomatis");
            return { sent: false, queued: true };
        }
        pushLog(tag, cleanWa, "offline", "Bot belum terhubung / belum scan QR");
        return { sent: false, queued: false, error: "Bot WhatsApp belum terkoneksi" };
    }

    try {
        await sendToNumberDirect(cleanWa, content);
        pushLog(tag, cleanWa, "sent", "Terkirim sukses");
        return { sent: true, queued: false };
    } catch (err) {
        pushLog(tag, cleanWa, "failed", err.message);
        return { sent: false, queued: false, error: err.message };
    }
}

async function sendToAllAdmins(content, tag = "admin") {
    const results = [];
    for (const adm of adminWaList) {
        const res = await sendReliable(adm, content, tag);
        results.push({ admin: adm, ...res });
    }
    return results;
}

// ═══════════════════════════════════════════════════════════════════
// HTTP Endpoints (Loopback Only)
// ═══════════════════════════════════════════════════════════════════
app.get("/health", (req, res) => {
    res.json({ ok: true, service: "remiblox-wa-bot", connected: isConnected });
});

app.get("/api/status", (req, res) => {
    res.json({
        ok: true,
        connected: isConnected,
        connecting: isConnecting,
        paired: hasPairedCreds(),
        phone: connectedPhone,
        name: connectedName,
        connectedSince,
        hasQR: Boolean(currentQrDataUrl),
        qrDataUrl: isConnected ? null : currentQrDataUrl,
        adminWaList,
        waVersion: activeWaVersion,
        retries: retryCount,
        badMacCount,
        lastDisconnectCode,
        lastDisconnectReason,
        lastActivity: lastActivityTime ? new Date(lastActivityTime).toISOString() : null,
        outboxPending: pendingOutbox.length,
        recentLogs: recentLogs.slice(0, 15),
    });
});

// Request 8-digit Pairing Code on a clean dedicated socket (instant & reliable)
app.post("/api/pairing-code", async (req, res) => {
    try {
        if (isConnected) {
            return res.status(409).json({ ok: false, error: "Bot WhatsApp sudah terkoneksi!" });
        }
        const digits = normalizeWaDigits(req.body?.phone || "");
        if (digits.length < 10 || digits.length > 15) {
            return res.status(400).json({ ok: false, error: "Masukkan nomor WhatsApp yang valid (contoh: 085924898055)." });
        }

        pairingInProgress = true;
        if (reconnectTimer) {
            clearTimeout(reconnectTimer);
            reconnectTimer = null;
        }
        if (!hasPairedCreds()) {
            clearSession();
        }

        await connectWhatsApp({ forPairingCode: true });
        await new Promise((r) => setTimeout(r, 2000));

        if (!sock || typeof sock.requestPairingCode !== "function") {
            pairingInProgress = false;
            return res.status(503).json({ ok: false, error: "Socket WA belum siap, coba klik Minta Kode lagi." });
        }

        const rawCode = await sock.requestPairingCode(digits);
        const formatted = String(rawCode || "").replace(/(.{4})(?=.)/g, "$1-");
        console.log(`🔑 Pairing code dibuat untuk ${digits}: ${formatted}`);
        res.json({ ok: true, phone: digits, pairingCode: formatted });
    } catch (err) {
        pairingInProgress = false;
        console.error("❌ Gagal buat pairing code:", err.message);
        res.status(500).json({ ok: false, error: err.message || "Gagal membuat pairing code." });
    }
});

// Update Admin WA recipients dynamically from /admin
app.put("/api/admin-numbers", (req, res) => {
    const raw = req.body?.numbers;
    const list = (Array.isArray(raw) ? raw : String(raw || "").split(","))
        .map((n) => normalizeWaDigits(n))
        .filter((n) => n.length >= 9 && n.length <= 15);
    if (list.length === 0) {
        return res.status(400).json({ ok: false, error: "Minimal 1 nomor WhatsApp admin valid wajib diisi." });
    }
    const unique = [...new Set(list)];
    saveAdminWaList(unique);
    res.json({ ok: true, adminWaList: unique, message: "Nomor WA penerima notifikasi admin disimpan!" });
});

// Soft reconnect without wiping paired session
app.post("/api/reconnect", (req, res) => {
    retryCount = 0;
    scheduleReconnect(500, "manual_admin_reconnect");
    res.json({ ok: true, message: "Memulai ulang koneksi WhatsApp (sesi tetap tersimpan)..." });
});

// Full logout & wipe session to pair a different WhatsApp number
app.post("/api/logout", async (req, res) => {
    console.log("🔑 Manual logout requested via /admin...");
    isConnected = false;
    retryCount = 0;
    currentQR = null;
    currentQrDataUrl = null;
    stopHealthCheck();
    try {
        if (sock) {
            await sock.logout().catch(() => {});
        }
    } catch {}
    teardownSocket();
    clearSession();
    scheduleReconnect(1500, "manual_admin_logout");
    res.json({ ok: true, message: "Sesi WhatsApp dihapus. Menyiapkan QR Code baru..." });
});

// Send test WhatsApp message to admin(s) or a specified number
app.post("/api/test-message", async (req, res) => {
    const target = req.body?.phone ? normalizeWaDigits(req.body.phone) : null;
    const text = `👑 *TES KONEKSI — REMIBLOX WA BOT*\n\nHalo Mimin! Bot WhatsApp REMIBLOX sedang *ONLINE & AKTIF* ✅\n\n🌐 Web: ${SITE_URL}\n📱 Bot: ${connectedPhone || "-"}\n⏰ Waktu: ${timestampWita()}`;
    if (target) {
        const result = await sendReliable(target, { text }, "test");
        return res.status(result.sent ? 200 : 503).json({
            ok: result.sent,
            message: result.sent ? `Pesan tes terkirim ke ${target}!` : (result.error || "Bot belum online."),
            result,
        });
    }
    const results = await sendToAllAdmins({ text }, "test");
    const sentCount = results.filter((r) => r.sent).length;
    res.status(sentCount > 0 ? 200 : 503).json({
        ok: sentCount > 0,
        message: sentCount > 0
            ? `Pesan tes berhasil dikirim ke ${sentCount} nomor Admin WA!`
            : "Bot belum terkoneksi. Scan QR atau masukkan Pairing Code dulu ya.",
        results,
    });
});

// ═══ ORDER EVENT: Paid / Delivered / Worker Failed ═══
app.post("/api/notify-order", async (req, res) => {
    try {
        const {
            event = "paid",
            orderCode,
            username,
            robux,
            total,
            paymentLabel,
            buyerPhone,
            buyerEmail,
            errorReason,
            proofBase64,
            proofCaption,
            manualDelivery = false,
            manualReason = null,
        } = req.body || {};

        if (!orderCode || !username) {
            return res.status(400).json({ ok: false, error: "orderCode & username wajib diisi" });
        }

        const cleanBuyerWa = normalizeWaDigits(buyerPhone || "");
        const buyerWaLink = cleanBuyerWa ? `https://wa.me/${cleanBuyerWa}` : "-";
        const trackUrl = `${SITE_URL}/?order=${encodeURIComponent(orderCode)}`;
        const fmtTotal = formatIDR(total);
        const fmtRobux = `${formatNum(robux)} R$`;

        let buyerResult = null;
        let adminResults = [];

        if (event === "paid") {
            const isManual = manualDelivery === true || manualDelivery === "true";
            const buyerStatusLine = isManual
                ? (manualReason === "under18"
                    ? "⏳ Status: *Akun <18 Tahun — sedang diverifikasi admin, Robux segera dikirim*"
                    : "⏳ Status: *Sedang diproses admin, Robux segera dikirim*")
                : "⚡ Status: *Sedang dikirim otomatis (1 detik masuk)*";
            const adminHeader = isManual
                ? "🚨 *ORDER LUNAS — PERLU KIRIM MANUAL!*"
                : "💰 *ORDER MASUK LUNAS — REMIBLOX*";
            const adminActionLine = isManual
                ? (manualReason === "under18"
                    ? "⚠️ Akun *<18 Tahun*: Robux *TIDAK* dikirim otomatis.\n👉 Buka Panel Admin → Pesanan → klik *Kirim Worker* sekarang."
                    : "⚠️ Pengiriman otomatis sedang *DIJEDA*.\n👉 Buka Panel Admin → Pesanan → klik *Kirim Worker* sekarang.")
                : "⚙️ Sistem otomatis memproses pengiriman Robux.";
            const buyerMsg = `✨ *PEMBAYARAN DITERIMA — REMIBLOX*

Halo Kak *@${username}*! Pembayaran kamu sudah terkonfirmasi LUNAS ✅

🧾 Order ID: *${orderCode}*
🪙 Nominal: *${fmtRobux}*
💰 Total Bayar: *${fmtTotal}* (${paymentLabel || "QRIS Otomatis"})
${buyerStatusLine}

Cek status & bukti resi kapan saja:
${trackUrl}

Terima kasih sudah berbelanja di *REMIBLOX* 👑`;

            const adminMsg = `${adminHeader}

🧾 Order ID: *${orderCode}*
👤 Roblox: *@${username}*
🪙 Nominal: *${fmtRobux}*
💵 Total: *${fmtTotal}* (${paymentLabel || "QRIS"})
📱 WA Pembeli: ${buyerWaLink}
📧 Email: ${buyerEmail || "-"}
⏰ Waktu: ${timestampWita()}

${adminActionLine}
🔧 Panel Admin: ${SITE_URL}/admin`;

            if (cleanBuyerWa) {
                buyerResult = await sendReliable(cleanBuyerWa, { text: buyerMsg }, "order_paid_buyer");
            }
            adminResults = await sendToAllAdmins({ text: adminMsg }, "order_paid_admin");
        } else if (event === "delivered") {
            const buyerMsg = `🎉 *ROBUX BERHASIL DIKIRIM — REMIBLOX*

Halo Kak *@${username}*! Pesanan Robux kamu sudah *SELESAI & LANGSUNG MASUK* ke akun Roblox kamu ✅

🧾 Order ID: *${orderCode}*
🪙 Nominal: *${fmtRobux}*
💰 Total: *${fmtTotal}*
⏰ Selesai: ${timestampWita()}

Silakan cek saldo Robux di akun kamu ya! Kalau puas dengan pelayanan kami, boleh banget kasih rating ⭐5 di *${SITE_URL}* 💛

Terima kasih & ditunggu order berikutnya! 👑`;

            const adminMsg = `✅ *ORDER SELESAI TERKIRIM — REMIBLOX*

🧾 Order ID: *${orderCode}*
👤 Roblox: *@${username}*
🪙 Nominal: *${fmtRobux}*
💵 Total: *${fmtTotal}*
📱 WA Pembeli: ${buyerWaLink}
⏰ Selesai: ${timestampWita()}`;

            if (cleanBuyerWa) {
                if (proofBase64 && typeof proofBase64 === "string" && proofBase64.length > 100) {
                    const imgBuf = Buffer.from(proofBase64, "base64");
                    buyerResult = await sendReliable(
                        cleanBuyerWa,
                        { image: imgBuf, caption: proofCaption || buyerMsg },
                        "order_delivered_proof_buyer"
                    );
                } else {
                    buyerResult = await sendReliable(cleanBuyerWa, { text: buyerMsg }, "order_delivered_buyer");
                }
            }
            adminResults = await sendToAllAdmins({ text: adminMsg }, "order_delivered_admin");
        } else if (event === "worker_failed") {
            const adminMsg = `🚨 *PENGIRIMAN ROBUX PERLU CEK MANUAL — REMIBLOX*

🧾 Order ID: *${orderCode}*
👤 Roblox: *@${username}*
🪙 Nominal: *${fmtRobux}*
💵 Total: *${fmtTotal}*
📱 WA Pembeli: ${buyerWaLink}
❌ Catatan Worker: ${errorReason || "Gagal kirim otomatis"}
⏰ Waktu: ${timestampWita()}

👉 Silakan cek di ${SITE_URL}/admin → Pesanan / Robux Worker, lalu hubungi pembeli via link WA di atas jika perlu bantuan 2SV / kirim ulang.`;

            adminResults = await sendToAllAdmins({ text: adminMsg }, "order_failed_admin");
        }

        res.json({
            ok: true,
            event,
            orderCode,
            buyer: buyerResult,
            admins: adminResults,
        });
    } catch (err) {
        console.error("❌ Error /api/notify-order:", err.message);
        res.status(500).json({ ok: false, error: err.message });
    }
});

app.listen(PORT, HOST, () => {
    console.log(`\n🚀 REMIBLOX WhatsApp Bot aktif di http://${HOST}:${PORT}`);
    console.log(`👑 Admin WA penerima notifikasi: ${adminWaList.join(", ")}`);
    void connectWhatsApp();
});
