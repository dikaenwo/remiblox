import express from "express";
import dotenv from "dotenv";
import crypto from "crypto";
import fs from "fs";
import path from "path";
import os from "os";
import { execFile } from "child_process";
import { promisify } from "util";
import { fileURLToPath } from "url";

dotenv.config();

const execFileAsync = promisify(execFile);
const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const HOST = process.env.HOST || "127.0.0.1";
const PORT = Number(process.env.PORT || 3003);
const WORKER_SECRET = (process.env.ROBUX_WORKER_SECRET || "").trim();
const DEFAULT_CALLBACK_URL = (process.env.LARAVEL_CALLBACK_URL || "").trim();

const DATA_DIR = path.join(__dirname, "data");
const PROOFS_DIR = path.join(DATA_DIR, "proofs");
const STATE_FILE = path.join(DATA_DIR, "state.json");
const COOKIES_FILE = path.join(DATA_DIR, "cookies.enc");
const VAULT_KEY_FILE = path.join(DATA_DIR, ".vault_key");
const RECEIPT_SCRIPT = path.join(__dirname, "receipt_gen.py");

fs.mkdirSync(PROOFS_DIR, { recursive: true });

// ═══ Encrypted .ROBLOSECURITY Cookie Vault (AES-256-GCM, NEVER logged or written to state.json) ═══
const ROBLOX_COOKIE_WARNING =
    "_|WARNING:-DO-NOT-SHARE-THIS.--Sharing-this-will-allow-someone-to-log-in-as-you-and-to-steal-your-ROBUX-and-items.";
const ROBLOX_WEB_UA =
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36";

function getCookieVaultKey() {
    if (WORKER_SECRET) {
        return crypto.createHash("sha256").update(`remiblox-rbx-cookie-vault-v1:${WORKER_SECRET}`, "utf8").digest();
    }
    try {
        if (fs.existsSync(VAULT_KEY_FILE)) {
            const existing = fs.readFileSync(VAULT_KEY_FILE, "utf8").trim();
            if (/^[0-9a-f]{64}$/i.test(existing)) return Buffer.from(existing, "hex");
        }
        const generated = crypto.randomBytes(32);
        fs.writeFileSync(VAULT_KEY_FILE, generated.toString("hex"), { mode: 0o600 });
        try { fs.chmodSync(VAULT_KEY_FILE, 0o600); } catch {}
        return generated;
    } catch {
        return crypto.createHash("sha256").update(`remiblox-rbx-fallback:${os.hostname()}:${__dirname}`, "utf8").digest();
    }
}

function loadCookieVault() {
    try {
        if (!fs.existsSync(COOKIES_FILE)) return {};
        const envelope = JSON.parse(fs.readFileSync(COOKIES_FILE, "utf8"));
        if (!envelope || envelope.v !== 1 || !envelope.iv || !envelope.tag || !envelope.data) return {};
        const key = getCookieVaultKey();
        const decipher = crypto.createDecipheriv("aes-256-gcm", key, Buffer.from(envelope.iv, "hex"));
        decipher.setAuthTag(Buffer.from(envelope.tag, "hex"));
        const plain = Buffer.concat([
            decipher.update(Buffer.from(envelope.data, "hex")),
            decipher.final(),
        ]).toString("utf8");
        const parsed = JSON.parse(plain);
        return parsed && typeof parsed === "object" ? parsed : {};
    } catch (e) {
        console.warn("⚠️ Failed to decrypt cookies.enc (starting empty):", e.message);
        return {};
    }
}

let cookieVault = loadCookieVault();

function saveCookieVault() {
    try {
        const key = getCookieVaultKey();
        const iv = crypto.randomBytes(12);
        const cipher = crypto.createCipheriv("aes-256-gcm", key, iv);
        const encrypted = Buffer.concat([
            cipher.update(JSON.stringify(cookieVault), "utf8"),
            cipher.final(),
        ]);
        const tag = cipher.getAuthTag();
        const envelope = {
            v: 1,
            iv: iv.toString("hex"),
            tag: tag.toString("hex"),
            data: encrypted.toString("hex"),
        };
        const tmp = COOKIES_FILE + ".tmp";
        fs.writeFileSync(tmp, JSON.stringify(envelope), { mode: 0o600 });
        try { fs.chmodSync(tmp, 0o600); } catch {}
        fs.renameSync(tmp, COOKIES_FILE);
        try { fs.chmodSync(COOKIES_FILE, 0o600); } catch {}
    } catch (e) {
        console.error("⚠️ Failed to save encrypted cookie vault:", e.message);
    }
}

function hasAccountCookie(name) {
    return typeof cookieVault[name] === "string" && cookieVault[name].length > 30;
}

function getAccountCookie(name) {
    return hasAccountCookie(name) ? cookieVault[name] : null;
}

function setAccountCookie(name, normalizedCookie) {
    cookieVault[name] = normalizedCookie;
    saveCookieVault();
}

function deleteAccountCookie(name) {
    if (Object.prototype.hasOwnProperty.call(cookieVault, name)) {
        delete cookieVault[name];
        saveCookieVault();
    }
}

/**
 * Normalize pasted .ROBLOSECURITY session cookie safely.
 * Handles full cookie, `Cookie: .ROBLOSECURITY=...; ...`, truncated `OBUX-and-items.|_...`, or bare `|_CAEQ...`.
 */
function normalizeRobloSecurityCookie(rawInput) {
    let s = String(rawInput || "").trim();
    if (!s) return null;

    s = s.replace(/^['"`]+|['"`]+$/g, "").trim();

    const headerMatch = s.match(/(?:^|;\s*)\.ROBLOSECURITY\s*=\s*([^;\r\n]+)/i);
    if (headerMatch) {
        s = headerMatch[1].trim();
    } else if (/^Cookie\s*:/i.test(s)) {
        s = s.replace(/^Cookie\s*:/i, "").trim().split(";")[0].trim();
    } else if (s.includes(";")) {
        s = s.split(";")[0].trim();
    }

    s = s.replace(/[\r\n\t ]+/g, "");

    if (!s.startsWith(ROBLOX_COOKIE_WARNING)) {
        const pipeIdx = s.indexOf("|_");
        if (pipeIdx !== -1) {
            s = ROBLOX_COOKIE_WARNING + s.slice(pipeIdx);
        }
    }

    if (s.length < 40 || /[\x00-\x1f\x7f]/.test(s)) {
        return null;
    }
    return s;
}

// ═══ Persistent State ═══
function loadState() {
    try {
        if (fs.existsSync(STATE_FILE)) {
            const parsed = JSON.parse(fs.readFileSync(STATE_FILE, "utf8"));
            return {
                accounts: parsed.accounts && typeof parsed.accounts === "object" ? parsed.accounts : {},
                jobs: Array.isArray(parsed.jobs) ? parsed.jobs : [],
                rr_cursor: Number.isInteger(parsed.rr_cursor) ? parsed.rr_cursor : 0,
            };
        }
    } catch (e) {
        console.error("⚠️ Failed to load state.json:", e.message);
    }
    return { accounts: {}, jobs: [], rr_cursor: 0 };
}

let state = loadState();

let hadStaleJobs = false;
for (const j of state.jobs) {
    if (j && (j.status === "queued" || j.status === "processing")) {
        j.status = "interrupted";
        j.message = "Worker di-restart saat pengiriman sedang antre/diproses. Cek manual sebelum kirim ulang.";
        j.finished_at = new Date().toISOString();
        hadStaleJobs = true;
    }
}

function saveState() {
    try {
        const tmp = STATE_FILE + ".tmp";
        fs.writeFileSync(tmp, JSON.stringify(state, null, 2));
        fs.renameSync(tmp, STATE_FILE);
    } catch (e) {
        console.error("⚠️ Failed to save state.json:", e.message);
    }
}

if (hadStaleJobs) {
    saveState();
}

function validateAccountName(name) {
    return typeof name === "string" && /^[a-zA-Z0-9_-]{2,40}$/.test(name);
}

function getAllAccountNames() {
    const names = new Set();
    for (const k of Object.keys(cookieVault)) {
        if (validateAccountName(k)) names.add(k);
    }
    for (const k of Object.keys(state.accounts || {})) {
        if (validateAccountName(k)) names.add(k);
    }
    return Array.from(names).sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
}

function nextWebAccountName() {
    const existing = new Set(getAllAccountNames());
    for (let i = 1; i <= 999; i++) {
        const cand = `web${i}`;
        if (!existing.has(cand)) return cand;
    }
    return `web_${Date.now().toString(36)}`;
}

function getAccountMeta(name) {
    if (!state.accounts[name]) {
        state.accounts[name] = {
            username: null,
            robux_balance: null,
            daily_limit: false,
            daily_limit_at: null,
            monthly_limit: false,
            limit_note: null,
            screen_state: "web_api",
            last_checked_at: null,
            last_error: null,
            total_sent_count: 0,
            total_sent_robux: 0,
            notes: "",
            avatar_url: null,
            tx_snapshot: null,
            roblox_plus: null,
            web_cookie_user_id: null,
            web_cookie_username: null,
            web_cookie_updated_at: null,
            web_cookie_expired: false,
            web_cookie_error: null,
        };
    }
    return state.accounts[name];
}

function getAccountWorkerJobs(accountName, username = null, limit = 30) {
    const uLow = username ? String(username).trim().replace(/^@/, "").toLowerCase() : null;
    const matched = [];
    for (const j of state.jobs) {
        if (!j) continue;
        if (Array.isArray(j.legs) && j.legs.length > 0) {
            const matchingLegs = j.legs.filter((lg) => {
                if (!lg || lg.container !== accountName) return false;
                if (uLow && lg.sender_username && String(lg.sender_username).toLowerCase() !== uLow) return false;
                return true;
            });
            if (matchingLegs.length > 0) {
                const leg = matchingLegs[0];
                matched.push({
                    id: j.id,
                    inv: j.inv || null,
                    container: accountName,
                    sender_username: leg.sender_username || j.sender_username || null,
                    recipient: j.recipient,
                    amount: leg.amount ?? j.amount,
                    dry_run: Boolean(j.dry_run),
                    status: leg.status || j.status,
                    message: leg.message || j.message,
                    transfer_id: leg.transfer_id || j.transfer_id || null,
                    proof_id: leg.proof_id || j.proof_id || j.id,
                    proof_file: leg.proof_file || j.proof_file || null,
                    created_at: j.created_at,
                });
            }
        } else if (j.container === accountName) {
            if (uLow && j.sender_username && String(j.sender_username).toLowerCase() !== uLow) continue;
            matched.push({
                id: j.id,
                inv: j.inv || null,
                container: accountName,
                sender_username: j.sender_username || null,
                recipient: j.recipient,
                amount: j.amount,
                dry_run: Boolean(j.dry_run),
                status: j.status,
                message: j.message,
                transfer_id: j.transfer_id || null,
                proof_id: j.proof_id || j.id,
                proof_file: j.proof_file || null,
                created_at: j.created_at,
            });
        }
        if (matched.length >= limit) break;
    }
    return matched;
}

// ═══ Daily Transfer Limit Reset Window (08:00 WITA == 07:00 WIB == 00:00 UTC) ═══
const DAY_MS = 24 * 60 * 60 * 1000;
const DAILY_RESET_UTC_HOUR = 0; // 08:00 WITA (UTC+8) == 07:00 WIB == 00:00 UTC (Roblox daily limit reset)
const DAILY_RESET_LABEL = "Reset 08.00 WITA";

function getDailyResetWindow(nowMs = Date.now()) {
    const d = new Date(nowMs);
    let startMs = Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate(), DAILY_RESET_UTC_HOUR, 0, 0, 0);
    if (nowMs < startMs) {
        startMs -= DAY_MS;
    }
    const nextResetMs = startMs + DAY_MS;
    return {
        startMs,
        nextResetMs,
        startIso: new Date(startMs).toISOString(),
        nextResetIso: new Date(nextResetMs).toISOString(),
    };
}

function computeWorkerSendStats(accountName, username = null) {
    const now = Date.now();
    const resetWin = getDailyResetWindow(now);
    const dayAgo = now - DAY_MS;
    const monthAgo = now - 30 * DAY_MS;
    const uLow = username ? String(username).trim().replace(/^@/, "").toLowerCase() : null;

    let sentDayRobux = 0;
    let sentDayCount = 0;
    let sent24hRobux = 0;
    let sent24hCount = 0;
    let sent30dRobux = 0;
    let sent30dCount = 0;

    for (const j of state.jobs) {
        if (!j || j.dry_run) continue;
        const ts = Date.parse(j.finished_at || j.created_at || "");
        if (!Number.isFinite(ts) || ts < monthAgo) continue;

        if (Array.isArray(j.legs) && j.legs.length > 0) {
            for (const lg of j.legs) {
                if (!lg || lg.container !== accountName || lg.status !== "sent") continue;
                if (uLow && lg.sender_username && String(lg.sender_username).toLowerCase() !== uLow) continue;
                const amt = Number(lg.amount) || 0;
                sent30dRobux += amt;
                sent30dCount += 1;
                if (ts >= dayAgo) {
                    sent24hRobux += amt;
                    sent24hCount += 1;
                }
                if (ts >= resetWin.startMs) {
                    sentDayRobux += amt;
                    sentDayCount += 1;
                }
            }
        } else if (j.container === accountName && j.status === "sent") {
            if (uLow && j.sender_username && String(j.sender_username).toLowerCase() !== uLow) continue;
            const amt = Number(j.delivered_amount ?? j.amount) || 0;
            sent30dRobux += amt;
            sent30dCount += 1;
            if (ts >= dayAgo) {
                sent24hRobux += amt;
                sent24hCount += 1;
            }
            if (ts >= resetWin.startMs) {
                sentDayRobux += amt;
                sentDayCount += 1;
            }
        }
    }

    return {
        sent_day_robux: sentDayRobux,
        sent_day_count: sentDayCount,
        sent_24h_robux: sent24hRobux,
        sent_24h_count: sent24hCount,
        sent_30d_robux: sent30dRobux,
        sent_30d_count: sent30dCount,
    };
}

function addJob(job) {
    const idx = state.jobs.findIndex((j) => j && j.id === job.id);
    if (idx !== -1) {
        state.jobs[idx] = job;
    } else {
        state.jobs.unshift(job);
    }
    if (state.jobs.length > 100) {
        state.jobs = state.jobs.slice(0, 100);
    }
    saveState();
}

// ═══ Signed Webhook Callback to Laravel ═══
function isAllowedCallbackUrl(urlStr) {
    if (!urlStr || typeof urlStr !== "string") return false;
    try {
        const u = new URL(urlStr);
        if (!["http:", "https:"].includes(u.protocol)) return false;
        const allowedHosts = new Set(["127.0.0.1", "localhost", "remiblox.store", "www.remiblox.store"]);
        if (DEFAULT_CALLBACK_URL) {
            try { allowedHosts.add(new URL(DEFAULT_CALLBACK_URL).hostname); } catch {}
        }
        return allowedHosts.has(u.hostname);
    } catch {
        return false;
    }
}

async function deliverCallback(callbackUrl, payload) {
    if (!callbackUrl || !isAllowedCallbackUrl(callbackUrl)) return false;
    const rawBody = JSON.stringify(payload);
    const sig = WORKER_SECRET
        ? crypto.createHmac("sha256", WORKER_SECRET).update(rawBody, "utf8").digest("hex")
        : "";
    const delays = [0, 1500, 4000, 8000];

    for (let attempt = 0; attempt < delays.length; attempt++) {
        if (delays[attempt] > 0) await new Promise((r) => setTimeout(r, delays[attempt]));
        try {
            const ctrl = new AbortController();
            const timer = setTimeout(() => ctrl.abort(), 12000);
            try {
                const headers = {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                };
                if (sig) headers["X-Worker-Signature"] = sig;
                const resp = await fetch(callbackUrl, {
                    method: "POST",
                    headers,
                    body: rawBody,
                    signal: ctrl.signal,
                });
                if (resp.ok) {
                    console.log(`✅ Callback delivered for ${payload.id} (${payload.status}) -> HTTP ${resp.status}`);
                    return true;
                }
                console.warn(`⚠️ Callback HTTP ${resp.status} for ${payload.id} (attempt ${attempt + 1})`);
            } finally {
                clearTimeout(timer);
            }
        } catch (err) {
            console.warn(`⚠️ Callback error for ${payload.id} (attempt ${attempt + 1}): ${err.message}`);
        }
    }
    return false;
}

// ═══ Concurrency, Reservations, Cooldowns, Limits & Round-Robin Planner ═══
const busyAccounts = new Set();
const activeSends = new Set();
const reservedBalance = new Map();
const accountCooldownUntil = new Map(); // accountName -> epoch ms (prevents Roblox HTTP 429 lock collisions)
const pendingLegs = [];
const MAX_CONCURRENT_SENDS = Number(process.env.MAX_CONCURRENT_SENDS || 4);
const ACCOUNT_SEND_COOLDOWN_MS = Number(process.env.ACCOUNT_SEND_COOLDOWN_MS || 3500);
const ACCOUNT_LOCK_COOLDOWN_MS = Number(process.env.ACCOUNT_LOCK_COOLDOWN_MS || 4500);
const LOCK_RETRY_DELAYS_MS = [2500, 4000];
const SERVER_5XX_RETRY_DELAY_MS = Number(process.env.SERVER_5XX_RETRY_DELAY_MS || 3000);
const MAX_SERVER_5XX_RETRIES = 1;
const MIN_ROBUX_PER_SEND = 10;
const LOW_BALANCE_DRAIN_THRESHOLD = Number(process.env.LOW_BALANCE_DRAIN_THRESHOLD || 1000);
const startedAt = new Date().toISOString();
let cooldownWakeTimer = null;

function getAccountCooldownRemaining(name, now = Date.now()) {
    const until = accountCooldownUntil.get(name) || 0;
    if (until <= now) {
        if (until) accountCooldownUntil.delete(name);
        return 0;
    }
    return until - now;
}

function setAccountCooldown(name, ms = ACCOUNT_SEND_COOLDOWN_MS) {
    if (!name || ms <= 0) return;
    const until = Date.now() + ms;
    const prev = accountCooldownUntil.get(name) || 0;
    if (until > prev) accountCooldownUntil.set(name, until);
}

function schedulePumpWakeup(delayMs) {
    const wait = Math.max(50, Math.min(10000, Math.ceil(delayMs)));
    if (cooldownWakeTimer) return;
    cooldownWakeTimer = setTimeout(() => {
        cooldownWakeTimer = null;
        pumpQueue();
    }, wait);
}

function getReserved(name) {
    return reservedBalance.get(name) || 0;
}

function addReserved(name, amount) {
    if (!amount || amount <= 0) return;
    reservedBalance.set(name, getReserved(name) + amount);
}

function releaseReserved(name, amount) {
    if (!amount || amount <= 0) return;
    const next = Math.max(0, getReserved(name) - amount);
    if (next === 0) reservedBalance.delete(name);
    else reservedBalance.set(name, next);
}

function computeAccountLimits(accountName, meta) {
    const now = Date.now();
    const resetWin = getDailyResetWindow(now);
    const snap =
        meta.tx_snapshot &&
        (!meta.username ||
            !meta.tx_snapshot.username ||
            String(meta.tx_snapshot.username).toLowerCase() === String(meta.username).toLowerCase())
            ? meta.tx_snapshot
            : null;

    let dailyFlagActive = Boolean(meta.daily_limit);
    if (dailyFlagActive && meta.daily_limit_at) {
        const flaggedAt = Date.parse(meta.daily_limit_at);
        if (Number.isFinite(flaggedAt) && flaggedAt < resetWin.startMs) {
            dailyFlagActive = false;
            meta.daily_limit = false;
            meta.daily_limit_at = null;
            if (!meta.monthly_limit) meta.limit_note = null;
        }
    }

    const overrideTs = meta.limit_override_at ? Date.parse(meta.limit_override_at) : NaN;
    const snapTs = snap?.checked_at ? Date.parse(snap.checked_at) : NaN;
    const snapOverridden = Number.isFinite(overrideTs) && (!Number.isFinite(snapTs) || overrideTs > snapTs);

    const dailyLimitCap = snap && typeof snap.daily_limit === "number" && snap.daily_limit > 0 ? snap.daily_limit : null;
    const monthlyLimitCap = snap && typeof snap.monthly_limit === "number" && snap.monthly_limit > 0 ? snap.monthly_limit : null;

    let dailyRemaining = null;
    let dailyUsed = null;
    let dailySnapshotFresh = false;
    if (dailyLimitCap !== null && !snapOverridden) {
        dailySnapshotFresh =
            Number.isFinite(snapTs) &&
            snapTs >= resetWin.startMs &&
            (!snap.daily_reset_at || snap.daily_reset_at === resetWin.startIso);
        if (dailySnapshotFresh && typeof snap.sent_day_robux === "number") {
            dailyUsed = snap.sent_day_robux;
            dailyRemaining = Math.max(0, dailyLimitCap - dailyUsed);
        } else {
            // Crossed 08:00 WITA reset before fresh sync -> count only worker sends since 08:00 WITA
            const ws = computeWorkerSendStats(accountName, meta.username);
            dailyUsed = ws.sent_day_robux;
            dailyRemaining = Math.max(0, dailyLimitCap - dailyUsed);
        }
    }
    if (dailyFlagActive) {
        dailyRemaining = 0;
    }

    let monthlyRemaining = null;
    let monthlyUsed = null;
    if (monthlyLimitCap !== null && !snapOverridden && snap && typeof snap.sent_30d_robux === "number") {
        monthlyUsed = snap.sent_30d_robux;
        monthlyRemaining = Math.max(0, monthlyLimitCap - monthlyUsed);
    }
    if (meta.monthly_limit) {
        monthlyRemaining = 0;
    }

    const dailyLimitReached = Boolean(
        dailyFlagActive || (dailyRemaining !== null && dailyRemaining < MIN_ROBUX_PER_SEND)
    );
    const monthlyLimitReached = Boolean(
        meta.monthly_limit || (monthlyRemaining !== null && monthlyRemaining < MIN_ROBUX_PER_SEND)
    );

    return {
        daily_limit: dailyLimitReached,
        daily_limit_cap: dailyLimitCap,
        daily_used: dailyUsed,
        daily_remaining: dailyRemaining,
        daily_snapshot_fresh: dailySnapshotFresh,
        daily_reset_at: resetWin.startIso,
        next_daily_reset_at: resetWin.nextResetIso,
        monthly_limit: monthlyLimitReached,
        monthly_limit_cap: monthlyLimitCap,
        monthly_used: monthlyUsed,
        monthly_remaining: monthlyRemaining,
    };
}

function getEffectiveBalance(acc, dryRun = false) {
    if (dryRun) {
        return acc.robux_balance === null || acc.robux_balance === undefined ? null : Number(acc.robux_balance) || 0;
    }
    if (acc.monthly_limit || acc.daily_limit) return 0;

    const reserved = getReserved(acc.name);
    const caps = [];
    if (acc.robux_balance !== null && acc.robux_balance !== undefined) {
        caps.push(Math.max(0, (Number(acc.robux_balance) || 0) - reserved));
    }
    if (acc.daily_remaining !== null && acc.daily_remaining !== undefined) {
        caps.push(Math.max(0, (Number(acc.daily_remaining) || 0) - reserved));
    }
    if (acc.monthly_remaining !== null && acc.monthly_remaining !== undefined) {
        caps.push(Math.max(0, (Number(acc.monthly_remaining) || 0) - reserved));
    }
    if (!caps.length) return null;
    return Math.min(...caps);
}

/**
 * Helper: true remaining Robux balance on an account after subtracting in-flight reservations.
 */
function getAvailableRawBalance(acc, dryRun = false) {
    if (acc.robux_balance === null || acc.robux_balance === undefined) return null;
    const reserved = dryRun ? 0 : getReserved(acc.name);
    return Math.max(0, (Number(acc.robux_balance) || 0) - reserved);
}

/**
 * Helper: can this account's ENTIRE remaining Robux balance be drained cleanly to 0 R$ right now
 * (i.e. balance >= 10 R$, and both daily & monthly transfer limits have enough remaining quota)?
 */
function canDrainBalanceToZero(acc, dryRun = false) {
    if (acc.monthly_limit || acc.daily_limit) return false;
    const availBal = getAvailableRawBalance(acc, dryRun);
    if (availBal === null || availBal < MIN_ROBUX_PER_SEND) return false;

    const reserved = dryRun ? 0 : getReserved(acc.name);
    if (acc.daily_remaining !== null && acc.daily_remaining !== undefined) {
        if (Math.max(0, (Number(acc.daily_remaining) || 0) - reserved) < availBal) return false;
    }
    if (acc.monthly_remaining !== null && acc.monthly_remaining !== undefined) {
        if (Math.max(0, (Number(acc.monthly_remaining) || 0) - reserved) < availBal) return false;
    }
    return true;
}

/**
 * Allocate `remainderAmount` across `poolAccounts` using persistent Round-Robin cursor
 * (single-leg fit first in rotated order, then multi-leg Auto-Split if needed).
 * Returns `{ ok, legs, split, nextCursorOriginName }` without mutating state until caller commits.
 */
function allocateWithRoundRobin(poolAccounts, allReadyAccounts, targetAmount, { dryRun = false, allowSplit = true, startOffset = null } = {}) {
    if (!poolAccounts.length) return { ok: false };

    const allN = allReadyAccounts.length;
    const baseIdx = startOffset !== null ? ((startOffset % allN) + allN) % allN : ((state.rr_cursor || 0) % allN);
    const poolSet = new Set(poolAccounts.map((a) => a.name));
    const rotatedPool = [
        ...allReadyAccounts.slice(baseIdx),
        ...allReadyAccounts.slice(0, baseIdx),
    ].filter((a) => poolSet.has(a.name));

    // 1. First single account in Round-Robin order with enough balance + daily/monthly limit
    for (const acc of rotatedPool) {
        const av = getEffectiveBalance(acc, dryRun);
        if (av === null || av >= targetAmount) {
            return {
                ok: true,
                split: false,
                rr_start: acc.name,
                advanceAfterName: acc.name,
                legs: [{
                    container: acc.name,
                    preferredContainer: acc.name,
                    pinned: false,
                    amount: targetAmount,
                }],
            };
        }
    }

    if (!allowSplit) {
        return { ok: false };
    }

    // 2. Auto-Split across rotated pool respecting each account's limit-capped capacity (>= 10 R$/leg)
    let remaining = targetAmount;
    const legs = [];
    for (const acc of rotatedPool) {
        if (remaining <= 0) break;
        const av = getEffectiveBalance(acc, dryRun);
        if (av !== null && av < MIN_ROBUX_PER_SEND) continue;

        let take = av === null ? remaining : Math.min(av, remaining);
        const after = remaining - take;

        if (after > 0 && after < MIN_ROBUX_PER_SEND) {
            take = remaining - MIN_ROBUX_PER_SEND;
            if (take < MIN_ROBUX_PER_SEND) continue;
        }

        legs.push({
            container: acc.name,
            preferredContainer: acc.name,
            pinned: true,
            amount: take,
        });
        remaining -= take;
    }

    if (remaining > 0) return { ok: false };

    return {
        ok: true,
        split: legs.length > 1,
        rr_start: rotatedPool[0]?.name || null,
        advanceAfterName: rotatedPool[0]?.name || null,
        legs,
    };
}

/**
 * Smart Allocation Planner: Drain-Low-Balance-First + Limit-Aware Round-Robin + Auto-Split
 *
 * Priority 0 (Exact Empty): If any account with healthy daily/monthly limits has exact `availBal === totalAmount`,
 *   drain it cleanly to 0 R$ in 1 leg.
 * Priority 1 (Drain Leftover + RR Remainder): If allowSplit is enabled and 1+ accounts have small leftover
 *   Robux (`10 <= availBal < totalAmount`) with healthy daily/monthly limits (can drain cleanly to 0 R$),
 *   drain the smallest leftover balance(s) FIRST, then fulfill the remainder using Round-Robin across other accounts
 *   (skipping any drain that would leave invalid `< 10 R$` dust on either side).
 * Priority 1.5 (Drain Small-Balance Single Leg): If an account has low balance (`<= LOW_BALANCE_DRAIN_THRESHOLD`)
 *   with healthy limits and `availBal >= totalAmount` leaving either `0` or `>= 10 R$` (no stranded `<10 R$` dust),
 *   prioritize consuming it before healthy high-balance accounts.
 * Priority 2 (Fair Round-Robin): Rotate across healthy accounts in Round-Robin order (single-leg fit first).
 * Priority 3 (Round-Robin Auto-Split): If no single account covers totalAmount, auto-split across rotated accounts.
 */
function planRoundRobinAllocation(readyAccounts, totalAmount, { dryRun = false, allowSplit = true, startOffset = null } = {}) {
    if (!readyAccounts.length) {
        return {
            ok: false,
            status: "no_available_emulator",
            error: "Tidak ada akun Web API aktif yang siap kirim (cek cookie, saldo, & limit harian/bulanan).",
        };
    }

    const n = readyAccounts.length;
    const commitCursorAfter = (accountName) => {
        if (!accountName) return;
        const pos = readyAccounts.findIndex((e) => e.name === accountName);
        if (pos >= 0) {
            state.rr_cursor = (pos + 1) % n;
            saveState();
        }
    };

    // Priority 0: Exact-empty single account (drains cleanly to 0 R$ in 1 leg!)
    const exactMatch = readyAccounts
        .filter((a) => canDrainBalanceToZero(a, dryRun) && getAvailableRawBalance(a, dryRun) === totalAmount)
        .sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }))[0];
    if (exactMatch) {
        commitCursorAfter(exactMatch.name);
        return {
            ok: true,
            strategy: "drain_exact",
            split: false,
            rr_start: exactMatch.name,
            legs: [{
                container: exactMatch.name,
                preferredContainer: exactMatch.name,
                pinned: true,
                amount: totalAmount,
            }],
        };
    }

    // Priority 1: Drain leftover low-balance accounts (10 <= availBal < totalAmount, daily/monthly limit OK) FIRST,
    // then fulfill remainder via Round-Robin across the other ready accounts!
    if (allowSplit && readyAccounts.length > 1) {
        const drainCandidates = readyAccounts
            .filter((a) => {
                if (!canDrainBalanceToZero(a, dryRun)) return false;
                const bal = getAvailableRawBalance(a, dryRun);
                return bal !== null && bal >= MIN_ROBUX_PER_SEND && bal <= LOW_BALANCE_DRAIN_THRESHOLD && bal < totalAmount;
            })
            .sort((a, b) => getAvailableRawBalance(a, dryRun) - getAvailableRawBalance(b, dryRun));

        if (drainCandidates.length > 0) {
            const drainedLegs = [];
            const drainedNames = new Set();
            let remaining = totalAmount;

            for (const cand of drainCandidates) {
                const bal = getAvailableRawBalance(cand, dryRun);
                const after = remaining - bal;
                // Only drain this candidate if it hits exact 0 or leaves >= MIN_ROBUX_PER_SEND (10 R$) for the next leg
                if (after < 0 || (after > 0 && after < MIN_ROBUX_PER_SEND)) continue;
                drainedLegs.push({
                    container: cand.name,
                    preferredContainer: cand.name,
                    pinned: true,
                    amount: bal,
                });
                drainedNames.add(cand.name);
                remaining = after;
                if (remaining === 0) break;
            }

            if (drainedLegs.length > 0) {
                if (remaining === 0) {
                    commitCursorAfter(drainedLegs[drainedLegs.length - 1].container);
                    return {
                        ok: true,
                        strategy: drainedLegs.length > 1 ? "drain_first_split" : "drain_exact",
                        split: drainedLegs.length > 1,
                        rr_start: drainedLegs[0].container,
                        legs: drainedLegs,
                    };
                }

                const restPool = readyAccounts.filter((a) => !drainedNames.has(a.name));
                const restPlan = allocateWithRoundRobin(restPool, readyAccounts, remaining, {
                    dryRun,
                    allowSplit: true,
                    startOffset,
                });
                if (restPlan.ok) {
                    commitCursorAfter(restPlan.advanceAfterName);
                    const combinedLegs = [
                        ...drainedLegs,
                        ...restPlan.legs.map((lg) => ({ ...lg, pinned: true })),
                    ];
                    return {
                        ok: true,
                        strategy: "drain_first_round_robin_split",
                        split: combinedLegs.length > 1,
                        rr_start: drainedLegs[0].container,
                        legs: combinedLegs,
                    };
                }
            }
        }
    }

    // Priority 1.5: Drain low-balance account (<= LOW_BALANCE_DRAIN_THRESHOLD) on smaller orders
    // without creating <10 R$ stranded dust (leaves 0 or >= 10 R$).
    const lowBalSingle = readyAccounts
        .filter((a) => {
            if (!canDrainBalanceToZero(a, dryRun)) return false;
            const bal = getAvailableRawBalance(a, dryRun);
            if (bal === null || bal > LOW_BALANCE_DRAIN_THRESHOLD || bal < totalAmount) return false;
            const leftover = bal - totalAmount;
            return leftover === 0 || leftover >= MIN_ROBUX_PER_SEND;
        })
        .sort((a, b) => getAvailableRawBalance(a, dryRun) - getAvailableRawBalance(b, dryRun))[0];
    if (lowBalSingle) {
        commitCursorAfter(lowBalSingle.name);
        return {
            ok: true,
            strategy: "drain_low_balance",
            split: false,
            rr_start: lowBalSingle.name,
            legs: [{
                container: lowBalSingle.name,
                preferredContainer: lowBalSingle.name,
                pinned: false,
                amount: totalAmount,
            }],
        };
    }

    // Priority 2 & 3: Standard Limit-Aware Round-Robin (single-leg fit first, then Auto-Split fallback)
    const rrPlan = allocateWithRoundRobin(readyAccounts, readyAccounts, totalAmount, {
        dryRun,
        allowSplit,
        startOffset,
    });
    if (rrPlan.ok) {
        commitCursorAfter(rrPlan.advanceAfterName);
        return {
            ok: true,
            strategy: rrPlan.split ? "round_robin_split" : "round_robin",
            split: rrPlan.split,
            rr_start: rrPlan.rr_start,
            legs: rrPlan.legs,
        };
    }

    if (!allowSplit) {
        return {
            ok: false,
            status: "insufficient_balance",
            error: `Tidak ada satu akun dengan saldo & sisa limit harian/bulanan >= ${totalAmount.toLocaleString("id-ID")} Robux.`,
        };
    }

    const totalAvail = readyAccounts.reduce((sum, e) => sum + (getEffectiveBalance(e, dryRun) || 0), 0);
    return {
        ok: false,
        status: "insufficient_balance",
        error: `Total kapasitas kirim gabungan (saldo & sisa limit harian/bulanan) semua akun siap (${totalAvail.toLocaleString("id-ID")} R$) tidak mencukupi untuk ${totalAmount.toLocaleString("id-ID")} R$.`,
    };
}

// Instant (<1ms) Pure Web API Account Inventory (ZERO Docker / Redroid overhead!)
function listAccounts() {
    const names = getAllAccountNames();
    return names.map((name) => {
        const meta = getAccountMeta(name);
        const hasCookie = hasAccountCookie(name);
        const hasValidCookie = hasCookie && !meta.web_cookie_expired;
        const busy = busyAccounts.has(name);
        const lim = computeAccountLimits(name, meta);

        let deliveryStatus = "offline";
        if (hasValidCookie) {
            if (busy) deliveryStatus = "busy";
            else if (lim.monthly_limit) deliveryStatus = "monthly_limit";
            else if (lim.daily_limit) deliveryStatus = "daily_limit";
            else if (meta.robux_balance !== null && meta.robux_balance < MIN_ROBUX_PER_SEND) deliveryStatus = "empty_balance";
            else deliveryStatus = "ready";
        } else if (hasCookie && meta.web_cookie_expired) {
            deliveryStatus = "cookie_expired";
        } else {
            deliveryStatus = "not_logged_in";
        }

        const statusText = hasValidCookie
            ? "Web API Aktif"
            : (hasCookie && meta.web_cookie_expired ? "Cookie Expired" : "Belum Ada Cookie");

        const accObj = {
            name,
            running: hasValidCookie,
            docker_running: false,
            is_web_only: true,
            send_mode: hasValidCookie ? "web_api" : "offline",
            container_state: "web_api",
            status_text: statusText,
            busy,
            delivery_status: deliveryStatus,
            username: meta.username,
            avatar_url: meta.avatar_url || null,
            robux_balance: meta.robux_balance,
            daily_limit: lim.daily_limit,
            daily_used: lim.daily_used,
            daily_remaining: lim.daily_remaining,
            daily_reset_at: lim.daily_reset_at,
            next_daily_reset_at: lim.next_daily_reset_at,
            monthly_limit: lim.monthly_limit,
            monthly_remaining: lim.monthly_remaining,
            limit_note: meta.limit_note,
            screen_state: "web_api",
            last_checked_at: meta.last_checked_at,
            last_error: meta.last_error,
            total_sent_count: meta.total_sent_count || 0,
            total_sent_robux: meta.total_sent_robux || 0,
            notes: meta.notes || "",
            worker_stats: computeWorkerSendStats(name, meta.username),
            tx_snapshot: meta.tx_snapshot || null,
            has_web_cookie: hasCookie,
            web_cookie_username: meta.web_cookie_username || null,
            web_cookie_user_id: meta.web_cookie_user_id || null,
            web_cookie_expired: Boolean(meta.web_cookie_expired),
            web_cookie_error: meta.web_cookie_error || null,
            web_cookie_updated_at: meta.web_cookie_updated_at || null,
            roblox_plus: meta.roblox_plus || null,
        };
        accObj.effective_capacity = getEffectiveBalance(accObj, false);
        return accObj;
    });
}

// ═══ FIFO Parallel Send Queue ═══
let pumpingQueue = false;
async function pumpQueue() {
    if (pumpingQueue || pendingLegs.length === 0) return;
    pumpingQueue = true;
    try {
        while (pendingLegs.length > 0 && activeSends.size < MAX_CONCURRENT_SENDS) {
            const now = Date.now();
            const accounts = listAccounts();
            const nonBusyReady = accounts.filter(
                (e) => e.running && !busyAccounts.has(e.name) && e.delivery_status !== "not_logged_in" && !e.monthly_limit && !e.daily_limit
            );
            const idleReady = nonBusyReady.filter((e) => getAccountCooldownRemaining(e.name, now) === 0);

            let minCooldownWaitMs = Infinity;
            for (const acc of nonBusyReady) {
                const rem = getAccountCooldownRemaining(acc.name, now);
                if (rem > 0 && rem < minCooldownWaitMs) {
                    minCooldownWaitMs = rem;
                }
            }

            if (idleReady.length === 0) {
                if (Number.isFinite(minCooldownWaitMs)) {
                    schedulePumpWakeup(minCooldownWaitMs + 60);
                }
                break;
            }

            let dispatched = false;
            for (const acc of idleReady) {
                if (activeSends.size >= MAX_CONCURRENT_SENDS) break;

                let matchIdx = pendingLegs.findIndex((item) => item.legTask.pinned && item.legTask.container === acc.name);
                if (matchIdx === -1) {
                    matchIdx = pendingLegs.findIndex(
                        (item) => !item.legTask.pinned && item.legTask.preferredContainer === acc.name && !item.legTask.excluded.has(acc.name)
                    );
                }
                if (matchIdx === -1) {
                    matchIdx = pendingLegs.findIndex((item) => {
                        if (item.legTask.pinned || item.legTask.excluded.has(acc.name)) return false;
                        const av = getEffectiveBalance(acc, item.legTask.dryRun);
                        return av === null || av >= item.legTask.amount;
                    });
                }

                if (matchIdx === -1) continue;

                const [queued] = pendingLegs.splice(matchIdx, 1);
                const task = queued.legTask;

                if (!task.dryRun && task.reservedOn && task.reservedOn !== acc.name) {
                    releaseReserved(task.reservedOn, task.amount);
                    addReserved(acc.name, task.amount);
                    task.reservedOn = acc.name;
                }

                if (task.cancelSignal && task.cancelSignal.cancelled) {
                    if (!task.dryRun && task.reservedOn) {
                        releaseReserved(task.reservedOn, task.amount);
                        task.reservedOn = null;
                    }
                    queued.resolve({
                        ok: false,
                        status: "cancelled",
                        container: acc.name,
                        amount: task.amount,
                        message: task.cancelSignal.reason || "Dibatalkan karena leg lain gagal.",
                    });
                    dispatched = true;
                    continue;
                }

                busyAccounts.add(acc.name);
                activeSends.add(acc.name);
                dispatched = true;

                executeSendOnAccount(acc.name, task.recipient, task.amount, {
                    inv: task.inv,
                    dryRun: task.dryRun,
                    proofId: task.proofId,
                    recordJob: false,
                    alreadyLocked: true,
                })
                    .then((res) => {
                        if (!task.dryRun && task.reservedOn) {
                            releaseReserved(task.reservedOn, task.amount);
                            task.reservedOn = null;
                        }
                        if (!task.dryRun && res) {
                            if (res.status === "sent") {
                                setAccountCooldown(acc.name, ACCOUNT_SEND_COOLDOWN_MS);
                            } else if (res.status === "transfer_lock") {
                                setAccountCooldown(acc.name, ACCOUNT_LOCK_COOLDOWN_MS);
                            }
                        }
                        queued.resolve(res);
                    })
                    .catch((err) => {
                        if (!task.dryRun && task.reservedOn) {
                            releaseReserved(task.reservedOn, task.amount);
                            task.reservedOn = null;
                        }
                        queued.reject(err);
                    })
                    .finally(() => {
                        busyAccounts.delete(acc.name);
                        activeSends.delete(acc.name);
                        setTimeout(() => pumpQueue(), 20);
                    });
            }

            if (!dispatched) {
                if (pendingLegs.length > 0 && Number.isFinite(minCooldownWaitMs)) {
                    schedulePumpWakeup(minCooldownWaitMs + 60);
                }
                break;
            }
        }
    } catch (e) {
        console.error("⚠️ pumpQueue error:", e.message);
    } finally {
        pumpingQueue = false;
    }
}

function enqueueLeg(legTask) {
    return new Promise((resolve, reject) => {
        if (!legTask.dryRun && legTask.container) {
            addReserved(legTask.container, legTask.amount);
            legTask.reservedOn = legTask.container;
        }
        pendingLegs.push({ legTask, resolve, reject });
        setTimeout(() => pumpQueue(), 5);
    });
}

// ═══ Roblox Web API Helpers (Sync & Transfer) ═══
const csrfTokenCache = new Map();
const webSyncInFlight = new Map();
const WEB_AUTO_REFRESH_MS = 90 * 1000;

async function robloxWebGet(url, cookie, timeoutMs = 10000) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    try {
        const resp = await fetch(url, {
            method: "GET",
            headers: {
                Cookie: `.ROBLOSECURITY=${cookie}`,
                "User-Agent": ROBLOX_WEB_UA,
                Accept: "application/json, text/plain, */*",
            },
            redirect: "manual",
            signal: ctrl.signal,
        });
        const text = await resp.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return { ok: resp.ok, status: resp.status, json, text };
    } finally {
        clearTimeout(timer);
    }
}

async function robloxWebPost(accountName, url, cookie, bodyObj, timeoutMs = 15000) {
    const doFetch = async (csrfToken) => {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), timeoutMs);
        try {
            const headers = {
                Cookie: `.ROBLOSECURITY=${cookie}`,
                "User-Agent": ROBLOX_WEB_UA,
                Accept: "application/json",
                "Content-Type": "application/json",
                Origin: "https://www.roblox.com",
                Referer: "https://www.roblox.com/",
            };
            if (csrfToken) headers["X-CSRF-TOKEN"] = csrfToken;

            const resp = await fetch(url, {
                method: "POST",
                headers,
                body: JSON.stringify(bodyObj ?? {}),
                redirect: "manual",
                signal: ctrl.signal,
            });
            const text = await resp.text();
            let json = null;
            try { json = JSON.parse(text); } catch {}
            return {
                ok: resp.ok,
                status: resp.status,
                json,
                text,
                csrf: resp.headers.get("x-csrf-token") || null,
                challengeType: resp.headers.get("rblx-challenge-type") || null,
                challengeId: resp.headers.get("rblx-challenge-id") || null,
            };
        } finally {
            clearTimeout(timer);
        }
    };

    const cachedCsrf = csrfTokenCache.get(accountName) || null;
    let res = await doFetch(cachedCsrf);
    if (res.status === 403 && res.csrf && !res.challengeType) {
        csrfTokenCache.set(accountName, res.csrf);
        res = await doFetch(res.csrf);
    } else if (res.csrf) {
        csrfTokenCache.set(accountName, res.csrf);
    }
    return res;
}

async function resolveRobloxUserByUsername(username) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 10000);
    try {
        const resp = await fetch("https://users.roblox.com/v1/usernames/users", {
            method: "POST",
            headers: {
                "User-Agent": ROBLOX_WEB_UA,
                Accept: "application/json",
                "Content-Type": "application/json",
            },
            body: JSON.stringify({ usernames: [username], excludeBannedUsers: true }),
            signal: ctrl.signal,
        });
        const json = await resp.json().catch(() => null);
        if (!resp.ok || !json || !Array.isArray(json.data)) {
            return { ok: false, error: `Gagal cek username ke Roblox API (HTTP ${resp.status}).` };
        }
        const exact = json.data.find(
            (u) => u && typeof u.name === "string" && u.name.toLowerCase() === username.toLowerCase()
        );
        if (!exact || !exact.id) {
            return { ok: false, notFound: true };
        }
        return {
            ok: true,
            id: Number(exact.id),
            name: String(exact.name),
            displayName: String(exact.displayName || exact.name),
        };
    } finally {
        clearTimeout(timer);
    }
}

function formatWitaDateParts(isoString) {
    if (!isoString) return { date: "-", time: "" };
    try {
        const d = new Date(isoString);
        if (Number.isNaN(d.getTime())) return { date: String(isoString), time: "" };
        const date = d.toLocaleDateString("id-ID", {
            timeZone: "Asia/Makassar",
            day: "2-digit",
            month: "short",
            year: "numeric",
        });
        const time = d.toLocaleTimeString("id-ID", {
            timeZone: "Asia/Makassar",
            hour: "2-digit",
            minute: "2-digit",
            hour12: false,
        }) + " WITA";
        return { date, time };
    } catch {
        return { date: String(isoString), time: "" };
    }
}

function formatWitaFullTimestamp(isoStr) {
    try {
        const d = isoStr ? new Date(isoStr) : new Date();
        const dateStr = d.toLocaleDateString("id-ID", {
            timeZone: "Asia/Makassar",
            day: "2-digit",
            month: "short",
            year: "numeric",
        });
        const timeStr = d.toLocaleTimeString("id-ID", {
            timeZone: "Asia/Makassar",
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
            hour12: false,
        });
        return `${dateStr}, ${timeStr} WITA`;
    } catch {
        return new Date().toISOString();
    }
}

async function generateWebReceiptPng(jobId, payload) {
    const fname = `${jobId}.png`;
    const outPath = path.join(PROOFS_DIR, fname);
    try {
        await execFileAsync("python3", [RECEIPT_SCRIPT, outPath, JSON.stringify(payload)], {
            timeout: 8000,
            encoding: "utf8",
        });
        return fs.existsSync(outPath) ? fname : null;
    } catch (e) {
        console.warn(`⚠️ Failed to render web receipt PNG for ${jobId}:`, e.message);
        return null;
    }
}

/**
 * 100% read-only parallel Roblox Web API snapshot (<1s):
 * Identity, Balance, Official Transfer Limits, 24h & 30d Totals, 25 Itemized Transfers, & Roblox Plus Status.
 */
async function fetchRobuxWebSnapshot(rawCookie) {
    const cookie = normalizeRobloSecurityCookie(rawCookie);
    if (!cookie) {
        const err = new Error("Format session cookie .ROBLOSECURITY tidak valid atau terlalu pendek.");
        err.code = "INVALID_COOKIE";
        err.httpStatus = 422;
        throw err;
    }

    const t0 = Date.now();
    const authResp = await robloxWebGet("https://users.roblox.com/v1/users/authenticated", cookie, 10000);
    if (authResp.status === 401 || authResp.status === 403 || !authResp.ok || !authResp.json?.id) {
        const err = new Error("Session cookie .ROBLOSECURITY tidak valid atau sudah kedaluwarsa (HTTP " + authResp.status + ").");
        err.code = "COOKIE_EXPIRED";
        err.httpStatus = 401;
        throw err;
    }

    const uid = Number(authResp.json.id);
    const username = String(authResp.json.name || "").trim();
    const displayName = String(authResp.json.displayName || username).trim();
    const resetWin = getDailyResetWindow();

    const [
        currencyRes,
        limitsRes,
        daySummaryRes,
        monthSummaryRes,
        transfersRes,
        blackbirdRes,
        premiumRes,
        avatarRes,
    ] = await Promise.allSettled([
        robloxWebGet(`https://economy.roblox.com/v1/users/${uid}/currency`, cookie, 10000),
        robloxWebGet("https://apis.roblox.com/transfer/v1/robux-transfer/user-transfer-limit", cookie, 10000),
        robloxWebGet(`https://economy.roblox.com/v2/users/${uid}/transaction-totals?timeFrame=Day&transactionType=summary`, cookie, 10000),
        robloxWebGet(`https://economy.roblox.com/v2/users/${uid}/transaction-totals?timeFrame=Month&transactionType=summary`, cookie, 10000),
        robloxWebGet(`https://economy.roblox.com/v2/users/${uid}/transactions?transactionType=CurrencyTransfer&limit=100`, cookie, 10000),
        robloxWebGet("https://apis.roblox.com/subscriptions/v2/user/subscriptions?ProductType=Blackbird&DescendingOrder=true&ResultsPerPage=5", cookie, 10000),
        robloxWebGet(`https://premiumfeatures.roblox.com/v1/users/${uid}/validate-membership`, cookie, 10000),
        robloxWebGet(`https://thumbnails.roblox.com/v1/users/avatar-headshot?userIds=${uid}&size=150x150&format=Png&isCircular=false`, cookie, 8000),
    ]);

    const getOkJson = (settled) =>
        settled.status === "fulfilled" && settled.value && settled.value.ok ? settled.value.json : null;

    const currencyJson = getOkJson(currencyRes);
    const limitsJson = getOkJson(limitsRes);
    const dayJson = getOkJson(daySummaryRes);
    const monthJson = getOkJson(monthSummaryRes);
    const transfersJson = getOkJson(transfersRes);
    const blackbirdJson = getOkJson(blackbirdRes);
    const premiumVal = getOkJson(premiumRes);
    const avatarJson = getOkJson(avatarRes);
    const avatarItem = Array.isArray(avatarJson?.data)
        ? (avatarJson.data.find((d) => Number(d?.targetId) === uid) || avatarJson.data[0])
        : null;
    const avatarUrl =
        avatarItem &&
        avatarItem.state === "Completed" &&
        typeof avatarItem.imageUrl === "string" &&
        /^https:\/\/[a-z0-9.-]*rbxcdn\.com\//i.test(avatarItem.imageUrl)
            ? avatarItem.imageUrl
            : null;

    // Collect CurrencyTransfer items; paginate if >100 transfers happened since today's 08:00 WITA reset
    const hasTransfersApi = Boolean(transfersJson && Array.isArray(transfersJson.data));
    const allTransferItems = hasTransfersApi ? [...transfersJson.data] : [];
    let nextCursor = hasTransfersApi ? transfersJson.nextPageCursor : null;
    for (let page = 0; page < 4 && nextCursor && allTransferItems.length > 0; page++) {
        const lastItem = allTransferItems[allTransferItems.length - 1];
        const lastMs = Date.parse(lastItem?.created || "");
        if (Number.isFinite(lastMs) && lastMs < resetWin.startMs) break;
        const pageRes = await robloxWebGet(
            `https://economy.roblox.com/v2/users/${uid}/transactions?transactionType=CurrencyTransfer&limit=100&cursor=${encodeURIComponent(nextCursor)}`,
            cookie,
            8000
        ).catch(() => null);
        if (!pageRes || !pageRes.ok || !Array.isArray(pageRes.json?.data) || pageRes.json.data.length === 0) break;
        allTransferItems.push(...pageRes.json.data);
        nextCursor = pageRes.json.nextPageCursor || null;
    }

    const balance = currencyJson && typeof currencyJson.robux === "number" ? currencyJson.robux : null;
    const dailyLimit = limitsJson && typeof limitsJson.dailyLimit === "number" ? limitsJson.dailyLimit : null;
    const monthlyLimit = limitsJson && typeof limitsJson.monthlyLimit === "number" ? limitsJson.monthlyLimit : null;
    const perTransferLimit = limitsJson && typeof limitsJson.perTransferLimit === "number" ? limitsJson.perTransferLimit : null;

    // Daily outgoing Robux strictly since latest 08:00 WITA (00:00 UTC) reset
    let sentDaySinceReset = null;
    if (hasTransfersApi) {
        sentDaySinceReset = 0;
        for (const item of allTransferItems) {
            if (!item) continue;
            const rawAmt = Number(item.currency?.amount ?? 0);
            const roleLow = String(item.details?.transferRole || "").toLowerCase();
            const isOut = rawAmt < 0 || roleLow === "sender";
            if (!isOut) continue;
            const createdMs = Date.parse(item.created || "");
            if (Number.isFinite(createdMs) && createdMs >= resetWin.startMs) {
                sentDaySinceReset += Math.abs(Math.round(rawAmt));
            }
        }
    }

    const sent24h = dayJson && typeof dayJson.outgoingRobuxTransferTotal === "number"
        ? Math.abs(Math.round(dayJson.outgoingRobuxTransferTotal))
        : null;
    const sentDay = sentDaySinceReset !== null ? sentDaySinceReset : sent24h;
    let sent30d = monthJson && typeof monthJson.outgoingRobuxTransferTotal === "number"
        ? Math.abs(Math.round(monthJson.outgoingRobuxTransferTotal))
        : null;
    if (sentDay !== null && (sent30d === null || sent30d < sentDay)) {
        sent30d = sentDay;
    }

    const transfers = [];
    if (hasTransfersApi) {
        for (const item of allTransferItems.slice(0, 25)) {
            if (!item) continue;
            const det = item.details || {};
            const rawAmt = Number(item.currency?.amount ?? 0);
            const roleLow = String(det.transferRole || "").toLowerCase();
            const isOut = rawAmt < 0 || roleLow === "sender";
            const recipient = det.counterPartyName ? String(det.counterPartyName).trim() : null;
            const { date, time } = formatWitaDateParts(item.created);
            transfers.push({
                date,
                time,
                created_at: item.created || null,
                recipient,
                description: isOut
                    ? (recipient ? `Kirim Robux ke @${recipient}` : "Transfer Robux Terkirim")
                    : (recipient ? `Terima Robux dari @${recipient}` : "Transfer Robux Diterima"),
                amount: Math.abs(Math.round(rawAmt)),
                direction: isOut ? "out" : "in",
                pending: Boolean(item.isPending),
                transfer_id: det.transferRequestId || item.idHash || null,
            });
        }
    }

    const nowMs = Date.now();
    const subs = Array.isArray(blackbirdJson?.subscriptions) ? blackbirdJson.subscriptions : [];
    const activeSub = subs.find((s) => Number(s?.expirationTimestampMs || 0) > nowMs) || null;
    const latestSub = activeSub || subs[0] || null;
    const expMs = Number(latestSub?.expirationTimestampMs || 0);
    const actMs = Number(latestSub?.activationTimestampMs || 0);
    const renewMs = Number(latestSub?.nextRenewalTimestampMs || 0);
    const plusActive = Boolean(activeSub);
    const isPremium = Boolean(premiumVal === true || plusActive);
    const features = latestSub?.productTypeMembershipDetails?.robloxSubscriptionMembershipDetails?.features || {};
    const daysLeft = plusActive && expMs > nowMs ? Math.max(0, Math.ceil((expMs - nowMs) / DAY_MS)) : 0;

    const robloxPlus = {
        active: plusActive,
        is_premium: isPremium,
        product_type: latestSub?.productKey?.type || (isPremium ? "Premium" : null),
        period_type: latestSub?.periodType || null,
        activated_at: actMs > 0 ? new Date(actMs).toISOString() : null,
        expires_at: expMs > 0 ? new Date(expMs).toISOString() : null,
        next_renewal_at: renewMs > 0 ? new Date(renewMs).toISOString() : null,
        auto_renew: Boolean(renewMs > nowMs),
        days_left: daysLeft,
        transfer_enabled: typeof features.isRobuxTransferEnabled === "boolean" ? features.isRobuxTransferEnabled : plusActive,
        elevated_limit: Boolean(features.isRobuxTransferElevatedLimitEnabled),
        discount_tier: features.virtualTransactionDiscountTierId || null,
        provider: latestSub?.paymentProvider || null,
        platform: latestSub?.purchasePlatform || null,
        checked_at: new Date().toISOString(),
    };

    const durationMs = Date.now() - t0;
    const checkedAt = new Date().toISOString();

    return {
        normalized_cookie: cookie,
        user_id: uid,
        username,
        display_name: displayName,
        avatar_url: avatarUrl,
        robux_balance: balance,
        roblox_plus: robloxPlus,
        snapshot: {
            source: "web_api",
            username,
            user_id: uid,
            balance,
            daily_limit: dailyLimit,
            monthly_limit: monthlyLimit,
            per_transfer_limit: perTransferLimit,
            is_parent_bound: Boolean(limitsJson?.isParentBound),
            eligible_higher_limits: Boolean(limitsJson?.isEligibleForHigherLimitsUpsell),
            sent_day_robux: sentDay,
            sent_24h_robux: sent24h,
            sent_30d_robux: sent30d,
            daily_remaining: dailyLimit !== null && sentDay !== null ? Math.max(0, dailyLimit - sentDay) : null,
            monthly_remaining: monthlyLimit !== null && sent30d !== null ? Math.max(0, monthlyLimit - sent30d) : null,
            daily_reset_at: resetWin.startIso,
            next_daily_reset_at: resetWin.nextResetIso,
            day_period_label: DAILY_RESET_LABEL,
            month_period_label: "30 Hari Terakhir",
            incoming_total_30d: monthJson && typeof monthJson.incomingRobuxTotal === "number" ? Math.round(monthJson.incomingRobuxTotal) : null,
            incoming_currency_30d: monthJson && typeof monthJson.currencyPurchasesTotal === "number" ? Math.round(monthJson.currencyPurchasesTotal) : null,
            incoming_transfers_30d: monthJson && typeof monthJson.incomingRobuxTransferTotal === "number" ? Math.round(monthJson.incomingRobuxTransferTotal) : null,
            pending_robux: monthJson && typeof monthJson.pendingRobuxTotal === "number" ? Math.round(monthJson.pendingRobuxTotal) : null,
            outgoing_purchases_30d: monthJson && typeof monthJson.purchasesTotal === "number" ? Math.abs(Math.round(monthJson.purchasesTotal)) : null,
            outgoing_total_30d: monthJson && typeof monthJson.outgoingRobuxTotal === "number" ? Math.abs(Math.round(monthJson.outgoingRobuxTotal)) : null,
            outgoing_total_day: dayJson && typeof dayJson.outgoingRobuxTotal === "number" ? Math.abs(Math.round(dayJson.outgoingRobuxTotal)) : null,
            transfers,
            estimated_after_sync: false,
            checked_at: checkedAt,
            duration_ms: durationMs,
        },
        duration_ms: durationMs,
    };
}

function applyWebSnapshotToMeta(name, webData, { updateUsername = true } = {}) {
    const meta = getAccountMeta(name);
    const prevUid = meta.web_cookie_user_id;
    if (updateUsername && webData.username) {
        meta.username = webData.username;
    }
    if (typeof webData.robux_balance === "number") {
        meta.robux_balance = webData.robux_balance;
    }
    if (webData.avatar_url) {
        meta.avatar_url = webData.avatar_url;
    } else if (prevUid && Number(prevUid) !== Number(webData.user_id)) {
        meta.avatar_url = null;
    }
    meta.screen_state = "web_api";
    meta.web_cookie_user_id = webData.user_id;
    meta.web_cookie_username = webData.username;
    meta.web_cookie_expired = false;
    meta.web_cookie_error = null;
    meta.roblox_plus = webData.roblox_plus;

    const prevSnap = meta.tx_snapshot || {};
    const snap = {
        ...webData.snapshot,
        daily_limit: webData.snapshot.daily_limit ?? prevSnap.daily_limit ?? 5000,
        monthly_limit: webData.snapshot.monthly_limit ?? prevSnap.monthly_limit ?? 10000,
    };
    if (typeof snap.daily_limit === "number" && typeof snap.sent_day_robux === "number") {
        snap.daily_remaining = Math.max(0, snap.daily_limit - snap.sent_day_robux);
    }
    if (typeof snap.monthly_limit === "number" && typeof snap.sent_30d_robux === "number") {
        snap.monthly_remaining = Math.max(0, snap.monthly_limit - snap.sent_30d_robux);
    }

    meta.tx_snapshot = snap;
    meta.limit_override_at = null;
    meta.limit_note = null;

    if (typeof snap.monthly_limit === "number" && typeof snap.sent_30d_robux === "number") {
        if (snap.monthly_limit - snap.sent_30d_robux < MIN_ROBUX_PER_SEND) {
            meta.monthly_limit = true;
            meta.limit_note = `Batas bulanan tercapai (${snap.sent_30d_robux.toLocaleString("id-ID")} / ${snap.monthly_limit.toLocaleString("id-ID")} R$).`;
        } else {
            meta.monthly_limit = false;
        }
    }
    if (typeof snap.daily_limit === "number" && typeof snap.sent_day_robux === "number") {
        if (snap.daily_limit - snap.sent_day_robux < MIN_ROBUX_PER_SEND) {
            meta.daily_limit = true;
            meta.daily_limit_at = new Date().toISOString();
            if (!meta.limit_note) {
                meta.limit_note = `Batas harian tercapai (${snap.sent_day_robux.toLocaleString("id-ID")} / ${snap.daily_limit.toLocaleString("id-ID")} R$).`;
            }
        } else {
            meta.daily_limit = false;
            meta.daily_limit_at = null;
        }
    }
    meta.last_error = null;
    meta.last_checked_at = new Date().toISOString();
    saveState();

    return {
        ok: true,
        source: "web_api",
        name,
        username: meta.username,
        avatar_url: meta.avatar_url || null,
        robux_balance: meta.robux_balance,
        daily_limit: Boolean(meta.daily_limit),
        daily_used: snap.sent_day_robux ?? null,
        daily_remaining: snap.daily_remaining ?? null,
        daily_reset_at: snap.daily_reset_at || null,
        next_daily_reset_at: snap.next_daily_reset_at || null,
        monthly_limit: Boolean(meta.monthly_limit),
        monthly_remaining: snap.monthly_remaining ?? null,
        limit_note: meta.limit_note,
        has_web_cookie: hasAccountCookie(name),
        web_cookie_username: meta.web_cookie_username,
        web_cookie_expired: false,
        web_cookie_error: null,
        roblox_plus: meta.roblox_plus,
        snapshot: snap,
        worker_stats: computeWorkerSendStats(name, meta.username),
        worker_jobs: getAccountWorkerJobs(name, meta.username, 25),
        duration_ms: webData.duration_ms,
    };
}

async function syncAccountViaWebCookie(name, { silent = false } = {}) {
    if (webSyncInFlight.has(name)) {
        return webSyncInFlight.get(name);
    }

    const cookie = getAccountCookie(name);
    if (!cookie) {
        return {
            ok: false,
            httpStatus: 422,
            status: "no_cookie",
            error: `Session cookie web belum dihubungkan untuk ${name}.`,
        };
    }

    const task = (async () => {
        const meta = getAccountMeta(name);
        try {
            const webData = await fetchRobuxWebSnapshot(cookie);
            return applyWebSnapshotToMeta(name, webData, { updateUsername: !meta.username });
        } catch (err) {
            if (err.code === "COOKIE_EXPIRED") {
                meta.web_cookie_expired = true;
                meta.web_cookie_error = err.message;
                saveState();
                return {
                    ok: false,
                    httpStatus: 401,
                    status: "cookie_expired",
                    error: err.message + " Silakan perbarui cookie .ROBLOSECURITY di panel admin.",
                };
            }
            if (!silent) {
                meta.web_cookie_error = err.message || "Gagal mengambil data dari Roblox Web API.";
                saveState();
            }
            return {
                ok: false,
                httpStatus: err.httpStatus || 502,
                status: "web_api_error",
                error: err.message || "Gagal menghubungi Roblox Web API.",
            };
        } finally {
            webSyncInFlight.delete(name);
        }
    })();

    webSyncInFlight.set(name, task);
    return task;
}

async function refreshAllWebCookieAccounts({ maxAgeMs = WEB_AUTO_REFRESH_MS } = {}) {
    const names = getAllAccountNames().filter((n) => hasAccountCookie(n));
    if (!names.length) return;
    const now = Date.now();
    const resetWin = getDailyResetWindow(now);
    const stale = names.filter((n) => {
        const meta = getAccountMeta(n);
        if (meta.web_cookie_expired) return false;
        if (!meta.avatar_url) return true;
        const snap = meta.tx_snapshot;
        const ts = snap?.source === "web_api" ? Date.parse(snap.checked_at || "") : 0;
        if (!Number.isFinite(ts) || ts < resetWin.startMs) return true;
        if (snap?.daily_reset_at !== resetWin.startIso) return true;
        return now - ts >= maxAgeMs;
    });
    if (!stale.length) return;
    await Promise.allSettled(stale.map((n) => syncAccountViaWebCookie(n, { silent: true })));
}

function maybeBackgroundRefreshWebAccounts() {
    refreshAllWebCookieAccounts({ maxAgeMs: WEB_AUTO_REFRESH_MS }).catch(() => {});
}

// ═══ Core Web API Transfer Execution ═══
function isExplicitLock429(resp) {
    if (!resp || resp.ok) return false;
    const body = resp.json || {};
    const errMsg = String(body.errorMessage || body.errors?.[0]?.message || "").toLowerCase();
    return (
        resp.status === 429 ||
        errMsg.includes("acquire lock") ||
        errMsg.includes("held by another process")
    );
}

function isTransientServer5xx(resp) {
    if (!resp || resp.ok) return false;
    const status = Number(resp.status || 0);
    return status === 500 || status === 502 || status === 503 || status === 504;
}

/**
 * Strict double-send guard before retrying a process-transfer HTTP 5xx:
 * Only returns safeToRetry=true when BOTH live balance === balanceBefore AND
 * live CurrencyTransfer ledger confirms zero matching outgoing transfer.
 */
async function verifyTransferNotDeducted(cookie, senderUserId, {
    balanceBefore,
    transferRequestId,
    recipientExact,
    amount,
    attemptStartedMs,
}) {
    if (typeof balanceBefore !== "number") {
        return { safeToRetry: false, alreadyDelivered: false, balanceNow: null, reason: "balanceBefore unknown" };
    }
    let uid = Number(senderUserId || 0);
    if (!uid) {
        const authRes = await robloxWebGet("https://users.roblox.com/v1/users/authenticated", cookie, 8000).catch(() => null);
        uid = Number(authRes?.ok ? authRes.json?.id : 0);
    }
    if (!uid) {
        return { safeToRetry: false, alreadyDelivered: false, balanceNow: null, reason: "senderUserId unknown" };
    }

    const [balRes, txRes] = await Promise.all([
        robloxWebGet(`https://economy.roblox.com/v1/users/${uid}/currency`, cookie, 10000).catch(() => null),
        robloxWebGet(`https://economy.roblox.com/v2/users/${uid}/transactions?transactionType=CurrencyTransfer&limit=10`, cookie, 10000).catch(() => null),
    ]);

    if (!balRes || !balRes.ok || typeof balRes.json?.robux !== "number") {
        return { safeToRetry: false, alreadyDelivered: false, balanceNow: null, reason: "live balance check failed" };
    }
    const balanceNow = balRes.json.robux;

    if (!txRes || !txRes.ok || !Array.isArray(txRes.json?.data)) {
        return { safeToRetry: false, alreadyDelivered: false, balanceNow, reason: "live CurrencyTransfer check failed" };
    }

    const targetLower = String(recipientExact || "").trim().toLowerCase();
    const minWindowMs = Number(attemptStartedMs || Date.now()) - 15000;
    const matchedTx = txRes.json.data.find((item) => {
        if (!item) return false;
        const det = item.details || {};
        const rawAmt = Number(item.currency?.amount ?? 0);
        const roleLow = String(det.transferRole || "").toLowerCase();
        const isOut = rawAmt < 0 || roleLow === "sender";
        if (!isOut) return false;

        if (transferRequestId && det.transferRequestId && String(det.transferRequestId) === String(transferRequestId)) {
            return true;
        }
        const cpName = String(det.counterPartyName || "").trim().toLowerCase();
        const txAmt = Math.abs(Math.round(rawAmt));
        const createdMs = Date.parse(item.created || "");
        return (
            Boolean(targetLower) &&
            cpName === targetLower &&
            txAmt === Number(amount) &&
            Number.isFinite(createdMs) &&
            createdMs >= minWindowMs
        );
    });

    if (matchedTx) {
        return {
            safeToRetry: false,
            alreadyDelivered: true,
            balanceNow,
            reason: `matching transfer found in Roblox ledger (${matchedTx.details?.transferRequestId || matchedTx.idHash || "recent"})`,
        };
    }

    if (balanceNow !== balanceBefore) {
        return {
            safeToRetry: false,
            alreadyDelivered: false,
            balanceNow,
            reason: `balance changed (${balanceBefore} -> ${balanceNow})`,
        };
    }

    return {
        safeToRetry: true,
        alreadyDelivered: false,
        balanceNow,
        reason: `verified 0 Robux deducted (balance=${balanceNow}, no matching CurrencyTransfer)`,
    };
}

function classifyTransferApiFailure(resp, meta, amount) {
    const body = resp.json || {};
    const reasonCode = typeof body.failureReason === "number" ? body.failureReason : null;
    const errMsg = String(body.errorMessage || body.errors?.[0]?.message || "").trim();
    const low = errMsg.toLowerCase();

    if (resp.status === 401) {
        meta.web_cookie_expired = true;
        meta.web_cookie_error = "Session cookie .ROBLOSECURITY kedaluwarsa saat mengirim Robux.";
        return {
            status: "cookie_expired",
            message: "Session cookie .ROBLOSECURITY sudah kedaluwarsa. Perbarui cookie di panel Robux Worker.",
        };
    }

    if (resp.challengeType) {
        return {
            status: "challenge_required",
            message: `Roblox meminta verifikasi keamanan (${resp.challengeType}) untuk transaksi ini.`,
        };
    }

    if (
        resp.status === 429 ||
        low.includes("acquire lock") ||
        low.includes("held by another process") ||
        low.includes("too many requests") ||
        low.includes("rate limit")
    ) {
        return {
            status: "transfer_lock",
            retryableLock: true,
            message: errMsg
                ? `Akun pengirim terkena kunci jeda Roblox (HTTP ${resp.status}): ${errMsg}`
                : `Akun pengirim terkena batas jeda sementara Roblox (HTTP ${resp.status}).`,
        };
    }

    if (reasonCode === 7 || low.includes("insufficient")) {
        return {
            status: "insufficient_balance",
            message: `Saldo Robux akun pengirim tidak mencukupi untuk mengirim ${amount} R$ (${errMsg || "insufficient funds"}).`,
        };
    }

    if (reasonCode === 6 || low.includes("transfer limit") || (low.includes("exceeded") && !low.includes("receiver") && !low.includes("recipient"))) {
        const snap = meta.tx_snapshot || {};
        const monthlyHit =
            typeof snap.monthly_limit === "number" &&
            typeof snap.sent_30d_robux === "number" &&
            snap.sent_30d_robux + amount > snap.monthly_limit;

        if (monthlyHit) {
            meta.monthly_limit = true;
            meta.limit_note = `Batas transfer bulanan tercapai (${errMsg || "transfer limit exceeded"}).`;
            return {
                status: "monthly_limit",
                message: `Akun pengirim mencapai batas kirim bulanan Roblox (${errMsg || "transfer limit exceeded"}).`,
            };
        }
        meta.daily_limit = true;
        meta.daily_limit_at = new Date().toISOString();
        meta.limit_note = `Batas transfer harian/bulanan tercapai (${errMsg || "transfer limit exceeded"}).`;
        return {
            status: "daily_limit",
            message: `Akun pengirim mencapai batas kirim harian/bulanan Roblox (${errMsg || "transfer limit exceeded"}).`,
        };
    }

    if (
        low.includes("recipient") ||
        low.includes("receiver") ||
        low.includes("parent") ||
        low.includes("not allowed") ||
        low.includes("disabled") ||
        (Array.isArray(body.ampRecourseActions) && body.ampRecourseActions.length > 0)
    ) {
        return {
            status: "recipient_restricted",
            message: `Akun penerima tidak dapat menerima transfer Robux saat ini (${errMsg || "restricted / parental control / batas terima"}).`,
        };
    }

    return {
        status: "error",
        message: errMsg ? `Roblox API menolak transfer (HTTP ${resp.status}): ${errMsg}` : `Roblox API merespons HTTP ${resp.status}.`,
    };
}

async function executeSendOnAccount(
    accountName,
    targetUsername,
    amount,
    { inv = null, dryRun = false, proofId = null, recordJob = true, alreadyLocked = false } = {}
) {
    if (!alreadyLocked) {
        if (busyAccounts.has(accountName)) {
            return { ok: false, status: "busy", message: `Akun ${accountName} sedang memproses transaksi lain.` };
        }
        busyAccounts.add(accountName);
        activeSends.add(accountName);
    }

    const t0 = Date.now();
    const meta = getAccountMeta(accountName);
    const jobId = proofId || `RBX-${Date.now().toString(36).toUpperCase()}`;

    const maybeRecord = (rec) => {
        if (recordJob) addJob(rec);
        else saveState();
    };

    try {
        const cookie = getAccountCookie(accountName);
        if (!cookie || meta.web_cookie_expired) {
            const rec = {
                id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                recipient: targetUsername, amount, dry_run: dryRun, source: "web_api",
                status: "cookie_expired",
                message: `Session cookie web untuk ${accountName} belum terpasang atau sudah kedaluwarsa.`,
                balance_before: meta.robux_balance, balance_after: meta.robux_balance,
                duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
            };
            maybeRecord(rec);
            return { ok: false, ...rec };
        }

        // 1. Resolve exact username -> userId
        const userRes = await resolveRobloxUserByUsername(targetUsername);
        if (!userRes.ok) {
            const status = userRes.notFound ? "user_not_found" : "error";
            const msg = userRes.notFound
                ? `Username @${targetUsername} tidak ditemukan di Roblox.`
                : userRes.error;
            const rec = {
                id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                recipient: targetUsername, amount, dry_run: dryRun, source: "web_api",
                status, message: msg,
                balance_before: meta.robux_balance, balance_after: meta.robux_balance,
                duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
            };
            maybeRecord(rec);
            return { ok: false, ...rec };
        }

        const recipientId = userRes.id;
        const recipientExact = userRes.name;
        const recipientDisplay = userRes.displayName;

        // 2 & 3. Initiate + Process Transfer with safe backoff retry:
        //  - Explicit HTTP 429 lock: rejects BEFORE Roblox deducts Robux (0% double-send risk)
        //  - Transient HTTP 5xx on initiate-transfer: 0 Robux deducted, safe 1x retry
        //  - Transient HTTP 5xx on process-transfer: wait 3s & verify live balance + CurrencyTransfer ledger === 0 deducted before 1x retry
        let lockAttempt = 0;
        let server5xxAttempt = 0;
        while (true) {
            const attemptStartedMs = Date.now();
            // 2. Initiate Transfer (pre-check & create RXT transferRequestId — 0 Robux deducted!)
            const initResp = await robloxWebPost(
                accountName,
                "https://apis.roblox.com/transfer/v1/robux-transfer/initiate-transfer",
                cookie,
                { recipientId, transferOrigin: 1 },
                15000
            );

            if (!initResp.ok || !initResp.json?.transferRequestId) {
                if (isExplicitLock429(initResp) && lockAttempt < LOCK_RETRY_DELAYS_MS.length) {
                    const delayMs = LOCK_RETRY_DELAYS_MS[lockAttempt++];
                    console.warn(`⏳ ${accountName} initiate-transfer HTTP 429 lock (${jobId}) — retry #${lockAttempt} dalam ${delayMs}ms...`);
                    await new Promise((r) => setTimeout(r, delayMs));
                    continue;
                }
                if (isTransientServer5xx(initResp) && server5xxAttempt < MAX_SERVER_5XX_RETRIES) {
                    server5xxAttempt++;
                    console.warn(`🔄 ${accountName} initiate-transfer HTTP ${initResp.status} (${jobId}) — 0 R$ terpotong, auto-retry #${server5xxAttempt} dalam ${SERVER_5XX_RETRY_DELAY_MS}ms...`);
                    await new Promise((r) => setTimeout(r, SERVER_5XX_RETRY_DELAY_MS));
                    continue;
                }
                const mapped = classifyTransferApiFailure(initResp, meta, amount);
                if (mapped.status === "transfer_lock") {
                    setAccountCooldown(accountName, ACCOUNT_LOCK_COOLDOWN_MS);
                }
                meta.last_error = mapped.message;
                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: dryRun, source: "web_api",
                    status: mapped.status, message: mapped.message,
                    balance_before: meta.robux_balance, balance_after: meta.robux_balance,
                    duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
                };
                maybeRecord(rec);
                return { ok: false, ...rec };
            }

            const initData = initResp.json;
            const transferRequestId = String(initData.transferRequestId);
            const senderInfo = initData.robuxTransfer?.sender || {};
            const requireRecipientAction = Boolean(initData.robuxTransfer?.requireRecipientAction);
            const minTransfer = typeof initData.minimumTransferAmount === "number" ? initData.minimumTransferAmount : MIN_ROBUX_PER_SEND;
            const maxTransfer = typeof initData.maximumTransferAmount === "number" ? initData.maximumTransferAmount : null;

            if (senderInfo.targetName && !meta.username) {
                meta.username = String(senderInfo.targetName);
            }
            const balanceBefore = typeof initData.senderRobuxBalance === "number"
                ? initData.senderRobuxBalance
                : meta.robux_balance;
            if (typeof balanceBefore === "number") {
                meta.robux_balance = balanceBefore;
            }
            meta.last_checked_at = new Date().toISOString();

            if (amount < minTransfer) {
                const msg = `Nominal ${amount} R$ di bawah batas minimal transfer Roblox (${minTransfer} R$).`;
                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: dryRun, source: "web_api", transfer_id: transferRequestId,
                    status: "error", message: msg,
                    balance_before: balanceBefore, balance_after: balanceBefore,
                    duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
                };
                maybeRecord(rec);
                return { ok: false, ...rec };
            }

            if (maxTransfer !== null && amount > maxTransfer) {
                const msg = `Nominal ${amount} R$ melebihi batas maksimal sekali kirim Roblox (${maxTransfer} R$).`;
                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: dryRun, source: "web_api", transfer_id: transferRequestId,
                    status: "amount_exceeds_max", message: msg,
                    balance_before: balanceBefore, balance_after: balanceBefore,
                    duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
                };
                maybeRecord(rec);
                return { ok: false, ...rec };
            }

            if (!dryRun && typeof balanceBefore === "number" && balanceBefore < amount) {
                const msg = `Saldo Robux ${accountName} (${balanceBefore.toLocaleString("id-ID")} R$) kurang dari ${amount.toLocaleString("id-ID")} R$.`;
                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: false, source: "web_api", transfer_id: transferRequestId,
                    status: "insufficient_balance", message: msg,
                    balance_before: balanceBefore, balance_after: balanceBefore,
                    duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
                };
                maybeRecord(rec);
                return { ok: false, ...rec };
            }

            // 3a. DRY-RUN: stop before process-transfer (0 Robux spent!)
            if (dryRun) {
                const durationMs = Date.now() - t0;
                const createdAt = new Date().toISOString();
                const proofFile = await generateWebReceiptPng(jobId, {
                    status: "dry_run_ok",
                    dry_run: true,
                    amount,
                    recipient: recipientExact,
                    recipient_display_name: recipientDisplay,
                    transfer_id: transferRequestId,
                    job_id: jobId,
                    inv,
                    timestamp_wita: formatWitaFullTimestamp(createdAt),
                    duration_ms: durationMs,
                    require_recipient_action: requireRecipientAction,
                });
                const actionNote = requireRecipientAction ? " (Info: penerima perlu Accept di menu Buy Robux)" : "";
                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: true, source: "web_api", transfer_id: transferRequestId,
                    status: "dry_run_ok",
                    message: `Dry-Run Web API sukses: @${recipientExact} (uid ${recipientId}) terverifikasi, siap kirim ${amount} R$ [${transferRequestId}] (0 Robux terpotong).${actionNote}`,
                    balance_before: balanceBefore, balance_after: balanceBefore,
                    duration_ms: durationMs, proof_file: proofFile, created_at: createdAt,
                };
                maybeRecord(rec);
                return { ok: true, ...rec };
            }

            // 3b. LIVE SEND: execute process-transfer/{transferRequestId}
            const procResp = await robloxWebPost(
                accountName,
                `https://apis.roblox.com/transfer/v1/robux-transfer/process-transfer/${encodeURIComponent(transferRequestId)}`,
                cookie,
                { robuxAmount: amount },
                15000
            );

            if (isExplicitLock429(procResp) && lockAttempt < LOCK_RETRY_DELAYS_MS.length) {
                const delayMs = LOCK_RETRY_DELAYS_MS[lockAttempt++];
                console.warn(`⏳ ${accountName} process-transfer HTTP 429 lock (${jobId}) — retry #${lockAttempt} dalam ${delayMs}ms...`);
                await new Promise((r) => setTimeout(r, delayMs));
                continue;
            }

            let verifiedDeliveredAfter5xx = false;
            if (isTransientServer5xx(procResp) && server5xxAttempt < MAX_SERVER_5XX_RETRIES) {
                console.warn(`⚠️ ${accountName} process-transfer HTTP ${procResp.status} (${jobId}) — menunggu ${SERVER_5XX_RETRY_DELAY_MS}ms lalu verifikasi saldo & ledger Roblox sebelum retry...`);
                await new Promise((r) => setTimeout(r, SERVER_5XX_RETRY_DELAY_MS));
                const senderUid = Number(senderInfo?.targetId || meta.tx_snapshot?.user_id || 0);
                const check = await verifyTransferNotDeducted(cookie, senderUid, {
                    balanceBefore,
                    transferRequestId,
                    recipientExact,
                    amount,
                    attemptStartedMs,
                });
                if (check.safeToRetry) {
                    server5xxAttempt++;
                    console.warn(`🔄 ${accountName} ${jobId}: ${check.reason} — aman auto-retry #${server5xxAttempt}!`);
                    continue;
                }
                if (check.alreadyDelivered && typeof check.balanceNow === "number" && check.balanceNow === balanceBefore - amount) {
                    console.warn(`✅ ${accountName} ${jobId}: HTTP ${procResp.status} tapi ledger & saldo Roblox mengonfirmasi transfer SUDAH masuk (${check.reason}) — tidak retry, tandai sukses.`);
                    verifiedDeliveredAfter5xx = true;
                } else {
                    console.warn(`🛑 ${accountName} ${jobId}: Batal auto-retry HTTP ${procResp.status} demi keamanan anti-dobel (${check.reason}).`);
                }
            }

            const durationMs = Date.now() - t0;
            const createdAt = new Date().toISOString();

            if ((procResp.ok && procResp.json?.success === true) || verifiedDeliveredAfter5xx) {
                setAccountCooldown(accountName, ACCOUNT_SEND_COOLDOWN_MS);
                const balanceAfter = typeof balanceBefore === "number" ? Math.max(0, balanceBefore - amount) : null;
                if (balanceAfter !== null) meta.robux_balance = balanceAfter;
                meta.daily_limit = false;
                meta.daily_limit_at = null;
                meta.monthly_limit = false;
                meta.limit_note = null;
                meta.last_error = null;
                meta.total_sent_count = (meta.total_sent_count || 0) + 1;
                meta.total_sent_robux = (meta.total_sent_robux || 0) + amount;

                if (meta.tx_snapshot && (!meta.username || !meta.tx_snapshot.username || String(meta.tx_snapshot.username).toLowerCase() === String(meta.username).toLowerCase())) {
                    const resetWin = getDailyResetWindow();
                    const snapCheckedMs = Date.parse(meta.tx_snapshot.checked_at || "");
                    if (
                        meta.tx_snapshot.daily_reset_at !== resetWin.startIso ||
                        !Number.isFinite(snapCheckedMs) ||
                        snapCheckedMs < resetWin.startMs
                    ) {
                        meta.tx_snapshot.sent_day_robux = 0;
                        meta.tx_snapshot.daily_reset_at = resetWin.startIso;
                        meta.tx_snapshot.next_daily_reset_at = resetWin.nextResetIso;
                        meta.tx_snapshot.day_period_label = DAILY_RESET_LABEL;
                    }
                    if (typeof meta.tx_snapshot.sent_day_robux === "number") {
                        meta.tx_snapshot.sent_day_robux += amount;
                        if (typeof meta.tx_snapshot.daily_limit === "number") {
                            meta.tx_snapshot.daily_remaining = Math.max(0, meta.tx_snapshot.daily_limit - meta.tx_snapshot.sent_day_robux);
                            if (meta.tx_snapshot.daily_remaining < MIN_ROBUX_PER_SEND) {
                                meta.daily_limit = true;
                                meta.daily_limit_at = createdAt;
                                meta.limit_note = `Sisa limit harian < ${MIN_ROBUX_PER_SEND} R$ (${meta.tx_snapshot.sent_day_robux.toLocaleString("id-ID")} / ${meta.tx_snapshot.daily_limit.toLocaleString("id-ID")} R$).`;
                            }
                        }
                    }
                    if (typeof meta.tx_snapshot.sent_30d_robux === "number") {
                        meta.tx_snapshot.sent_30d_robux += amount;
                        if (typeof meta.tx_snapshot.monthly_limit === "number") {
                            meta.tx_snapshot.monthly_remaining = Math.max(0, meta.tx_snapshot.monthly_limit - meta.tx_snapshot.sent_30d_robux);
                            if (meta.tx_snapshot.monthly_remaining < MIN_ROBUX_PER_SEND) {
                                meta.monthly_limit = true;
                                meta.limit_note = `Sisa limit bulanan < ${MIN_ROBUX_PER_SEND} R$ (${meta.tx_snapshot.sent_30d_robux.toLocaleString("id-ID")} / ${meta.tx_snapshot.monthly_limit.toLocaleString("id-ID")} R$).`;
                            }
                        }
                    }
                    meta.tx_snapshot.estimated_after_sync = true;
                }

                const proofFile = await generateWebReceiptPng(jobId, {
                    status: "sent",
                    dry_run: false,
                    amount,
                    recipient: recipientExact,
                    recipient_display_name: recipientDisplay,
                    transfer_id: transferRequestId,
                    job_id: jobId,
                    inv,
                    timestamp_wita: formatWitaFullTimestamp(createdAt),
                    duration_ms: durationMs,
                    require_recipient_action: requireRecipientAction,
                });

                // Background ledger sync after 3.5s so Roblox totals settle cleanly
                setTimeout(() => {
                    syncAccountViaWebCookie(accountName, { silent: true }).catch(() => {});
                }, 3500);

                const rec = {
                    id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                    recipient: recipientExact, amount, dry_run: false, source: "web_api", transfer_id: transferRequestId,
                    status: "sent",
                    message: `Robux berhasil dikirim via Web API ke @${recipientExact} (${amount.toLocaleString("id-ID")} R$ · ID ${transferRequestId}).`,
                    balance_before: balanceBefore, balance_after: balanceAfter,
                    duration_ms: durationMs, proof_file: proofFile, created_at: createdAt,
                };
                maybeRecord(rec);
                return { ok: true, ...rec };
            }

            const mapped = classifyTransferApiFailure(procResp, meta, amount);
            if (mapped.status === "transfer_lock") {
                setAccountCooldown(accountName, ACCOUNT_LOCK_COOLDOWN_MS);
            }
            meta.last_error = mapped.message;
            if (mapped.status === "daily_limit" || mapped.status === "monthly_limit") {
                setTimeout(() => {
                    syncAccountViaWebCookie(accountName, { silent: true }).catch(() => {});
                }, 500);
            }
            const rec = {
                id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
                recipient: recipientExact, amount, dry_run: false, source: "web_api", transfer_id: transferRequestId,
                status: mapped.status, message: mapped.message,
                balance_before: balanceBefore, balance_after: balanceBefore,
                duration_ms: durationMs, proof_file: null, created_at: createdAt,
            };
            maybeRecord(rec);
            return { ok: false, ...rec };
        }
    } catch (err) {
        meta.last_error = err.message;
        const rec = {
            id: jobId, proof_id: jobId, inv, container: accountName, sender_username: meta.username,
            recipient: targetUsername, amount, dry_run: dryRun, source: "web_api",
            status: "error", message: err.message,
            balance_before: meta.robux_balance, balance_after: meta.robux_balance,
            duration_ms: Date.now() - t0, proof_file: null, created_at: new Date().toISOString(),
        };
        maybeRecord(rec);
        return { ok: false, ...rec };
    } finally {
        if (!alreadyLocked) {
            busyAccounts.delete(accountName);
            activeSends.delete(accountName);
        }
        saveState();
    }
}

// ═══ Express API Server ═══
const app = express();
app.use(express.json());

// Auth middleware (timing-safe X-Worker-Secret, fail-closed when unset)
app.use((req, res, next) => {
    if (!WORKER_SECRET) {
        return res.status(503).json({ ok: false, error: "Worker secret not configured" });
    }
    const provided = String(req.get("X-Worker-Secret") || "");
    const a = Buffer.from(WORKER_SECRET, "utf8");
    const b = Buffer.from(provided, "utf8");
    if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
        return res.status(401).json({ ok: false, error: "Unauthorized" });
    }
    return next();
});

// GET /api/status — Overview & all Web API accounts (<5ms)
app.get("/api/status", async (req, res) => {
    try {
        if (String(req.query?.sync_web || "") === "1") {
            await refreshAllWebCookieAccounts({ maxAgeMs: 5000 }).catch(() => {});
        } else {
            maybeBackgroundRefreshWebAccounts();
        }
        const accounts = listAccounts();
        const totalRobux = accounts.reduce((sum, e) => sum + (typeof e.robux_balance === "number" ? e.robux_balance : 0), 0);
        const runningCount = accounts.filter((e) => e.running).length;
        const readyCount = accounts.filter((e) => e.delivery_status === "ready").length;
        const limitCount = accounts.filter((e) => e.monthly_limit || e.daily_limit).length;
        const totalSentRobux = accounts.reduce((sum, e) => sum + (e.total_sent_robux || 0), 0);
        const totalSentCount = accounts.reduce((sum, e) => sum + (e.total_sent_count || 0), 0);

        const readyAccs = accounts.filter(
            (e) => e.running && e.delivery_status !== "not_logged_in" && !e.monthly_limit && !e.daily_limit && (e.effective_capacity === null || e.effective_capacity >= MIN_ROBUX_PER_SEND)
        );
        const nextRr = readyAccs.length > 0 ? readyAccs[(state.rr_cursor || 0) % readyAccs.length].name : null;

        res.json({
            ok: true,
            running: true,
            mode: "web_api",
            started_at: startedAt,
            summary: {
                total_emulators: accounts.length,
                running_emulators: runningCount,
                ready_emulators: readyCount,
                limit_emulators: limitCount,
                total_robux: totalRobux,
                total_sent_robux: totalSentRobux,
                total_sent_count: totalSentCount,
                active_sends: activeSends.size,
                queued_legs: pendingLegs.length,
                max_concurrent: MAX_CONCURRENT_SENDS,
                rr_next: nextRr,
            },
            emulators: accounts,
            recent_jobs: state.jobs.slice(0, 20),
        });
    } catch (e) {
        res.status(500).json({ ok: false, error: e.message });
    }
});

// GET /api/jobs
app.get("/api/jobs", (req, res) => {
    res.json({ ok: true, jobs: state.jobs });
});

// GET /api/jobs/:id
app.get("/api/jobs/:id", (req, res) => {
    const id = String(req.params.id || "").replace(/[^A-Za-z0-9_-]/g, "");
    const job = state.jobs.find((j) => j && j.id === id);
    if (!job) return res.status(404).json({ ok: false, error: "Job tidak ditemukan" });
    return res.json({ ok: true, job });
});

// GET /api/jobs/:id/proof
app.get("/api/jobs/:id/proof", (req, res) => {
    const id = String(req.params.id || "").replace(/[^A-Za-z0-9_-]/g, "");
    const file = path.join(PROOFS_DIR, `${id}.png`);
    if (!fs.existsSync(file)) return res.status(404).json({ ok: false, error: "Bukti tidak ditemukan" });
    res.setHeader("Content-Type", "image/png");
    res.setHeader("Cache-Control", "private, max-age=300");
    fs.createReadStream(file).pipe(res);
});

// POST /api/web-accounts — Create a new Web API Roblox sender account via .ROBLOSECURITY cookie
app.post("/api/web-accounts", async (req, res) => {
    const rawCookie = String(req.body?.cookie || "");
    const notes = typeof req.body?.notes === "string" ? req.body.notes.trim().slice(0, 200) : "";
    const force = Boolean(req.body?.force);

    if (!rawCookie.trim()) {
        return res.status(422).json({ ok: false, error: "Session cookie .ROBLOSECURITY wajib diisi." });
    }

    try {
        const webData = await fetchRobuxWebSnapshot(rawCookie);

        if (!force && webData.user_id) {
            for (const existingName of getAllAccountNames()) {
                const em = state.accounts[existingName];
                if (em && hasAccountCookie(existingName) && Number(em.web_cookie_user_id) === Number(webData.user_id)) {
                    return res.status(409).json({
                        ok: false,
                        status: "duplicate_account",
                        existing_name: existingName,
                        username: webData.username,
                        error: `Akun @${webData.username} sudah terdaftar di slot ${existingName}. Gunakan tombol Update Cookie di ${existingName}, atau konfirmasi untuk membuat slot baru.`,
                    });
                }
            }
        }

        const name = nextWebAccountName();
        setAccountCookie(name, webData.normalized_cookie);
        csrfTokenCache.delete(name);
        const meta = getAccountMeta(name);
        meta.screen_state = "web_api";
        meta.notes = notes;
        meta.web_cookie_updated_at = new Date().toISOString();

        const synced = applyWebSnapshotToMeta(name, webData, { updateUsername: true });
        return res.status(201).json({
            ...synced,
            is_web_only: true,
            send_mode: "web_api",
            message: `Akun ${name} (@${webData.username}) berhasil ditambahkan (${(webData.duration_ms / 1000).toFixed(2)} dtk).`,
        });
    } catch (err) {
        return res.status(err.httpStatus || 422).json({
            ok: false,
            status: err.code === "COOKIE_EXPIRED" ? "cookie_expired" : "invalid_cookie",
            error: err.message || "Gagal memverifikasi session cookie Roblox.",
        });
    }
});

// DELETE /api/web-accounts/:name — Remove an account slot permanently
app.delete("/api/web-accounts/:name", (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    if (busyAccounts.has(name)) return res.status(409).json({ ok: false, error: `Akun ${name} sedang memproses pengiriman.` });
    deleteAccountCookie(name);
    csrfTokenCache.delete(name);
    delete state.accounts[name];
    saveState();
    return res.json({ ok: true, name, message: `Akun ${name} berhasil dihapus.` });
});

// POST /api/emulators/:name/cookie — Validate & update encrypted .ROBLOSECURITY cookie, then instant-sync (<1s)
app.post("/api/emulators/:name/cookie", async (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });

    const rawCookie = String(req.body?.cookie || "");
    const force = Boolean(req.body?.force);
    if (!rawCookie.trim()) {
        return res.status(422).json({ ok: false, error: "Session cookie .ROBLOSECURITY wajib diisi." });
    }

    try {
        const webData = await fetchRobuxWebSnapshot(rawCookie);
        const meta = getAccountMeta(name);

        if (
            !force &&
            meta.username &&
            webData.username &&
            String(meta.username).toLowerCase() !== String(webData.username).toLowerCase()
        ) {
            return res.status(409).json({
                ok: false,
                status: "username_mismatch",
                cookie_username: webData.username,
                emulator_username: meta.username,
                error: `Cookie milik @${webData.username}, sedangkan slot ${name} sebelumnya @${meta.username}. Konfirmasi jika ingin mengganti akun.`,
            });
        }

        setAccountCookie(name, webData.normalized_cookie);
        csrfTokenCache.delete(name);
        meta.web_cookie_updated_at = new Date().toISOString();
        const synced = applyWebSnapshotToMeta(name, webData, { updateUsername: true });
        return res.json({
            ...synced,
            message: `Session cookie @${webData.username} terverifikasi & terenkripsi (${(webData.duration_ms / 1000).toFixed(2)} dtk).`,
        });
    } catch (err) {
        return res.status(err.httpStatus || 422).json({
            ok: false,
            status: err.code === "COOKIE_EXPIRED" ? "cookie_expired" : "invalid_cookie",
            error: err.message || "Gagal memverifikasi session cookie Roblox.",
        });
    }
});

// DELETE /api/emulators/:name/cookie — Unlink stored Web Session Cookie
app.delete("/api/emulators/:name/cookie", (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    deleteAccountCookie(name);
    csrfTokenCache.delete(name);
    const meta = getAccountMeta(name);
    meta.web_cookie_user_id = null;
    meta.web_cookie_username = null;
    meta.web_cookie_updated_at = null;
    meta.web_cookie_expired = false;
    meta.web_cookie_error = null;
    meta.avatar_url = null;
    saveState();
    return res.json({ ok: true, name, message: `Session cookie untuk ${name} berhasil dilepas.` });
});

// GET /api/emulators/:name/transactions — Cached Transaction History + Roblox Plus + worker logs (instant)
app.get("/api/emulators/:name/transactions", (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    const meta = getAccountMeta(name);
    const lim = computeAccountLimits(name, meta);
    return res.json({
        ok: true,
        name,
        is_web_only: true,
        busy: busyAccounts.has(name),
        username: meta.username,
        avatar_url: meta.avatar_url || null,
        robux_balance: meta.robux_balance,
        daily_limit: lim.daily_limit,
        daily_used: lim.daily_used,
        daily_remaining: lim.daily_remaining,
        daily_reset_at: lim.daily_reset_at,
        next_daily_reset_at: lim.next_daily_reset_at,
        monthly_limit: lim.monthly_limit,
        monthly_remaining: lim.monthly_remaining,
        limit_note: meta.limit_note,
        has_web_cookie: hasAccountCookie(name),
        web_cookie_username: meta.web_cookie_username || null,
        web_cookie_expired: Boolean(meta.web_cookie_expired),
        web_cookie_error: meta.web_cookie_error || null,
        roblox_plus: meta.roblox_plus || null,
        snapshot: meta.tx_snapshot || null,
        worker_stats: computeWorkerSendStats(name, meta.username),
        worker_jobs: getAccountWorkerJobs(name, meta.username, 25),
    });
});

// POST /api/emulators/:name/transactions/sync — Live <1s Roblox Web API sync
app.post("/api/emulators/:name/transactions/sync", async (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    const result = await syncAccountViaWebCookie(name);
    return res.status(result.ok ? 200 : (result.httpStatus || 500)).json(result);
});

// POST /api/emulators/:name/refresh — Live <1s Roblox Web API refresh
app.post("/api/emulators/:name/refresh", async (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    const result = await syncAccountViaWebCookie(name);
    if (!result.ok) {
        return res.status(result.httpStatus || 422).json(result);
    }
    const meta = getAccountMeta(name);
    return res.json({
        ok: true,
        source: "web_api",
        name,
        screen: "web_api",
        username: meta.username,
        robux_balance: meta.robux_balance,
        roblox_plus: meta.roblox_plus,
        duration_ms: result.duration_ms,
        meta,
    });
});

// POST /api/emulators/:name/action — clear_limit & update_meta
app.post("/api/emulators/:name/action", (req, res) => {
    const name = req.params.name;
    if (!validateAccountName(name)) return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
    const action = String(req.body?.action || "");
    const meta = getAccountMeta(name);

    if (action === "clear_limit") {
        meta.daily_limit = false;
        meta.daily_limit_at = null;
        meta.monthly_limit = false;
        meta.limit_note = null;
        meta.limit_override_at = new Date().toISOString();
        meta.last_error = null;
        saveState();
        return res.json({ ok: true, message: `Status limit harian & bulanan ${name} di-reset.` });
    }
    if (action === "update_meta") {
        if (typeof req.body?.username === "string" && req.body.username.trim() !== "") {
            meta.username = req.body.username.trim().replace(/^@/, "");
        }
        if (typeof req.body?.notes === "string") {
            meta.notes = req.body.notes.trim().slice(0, 200);
        }
        saveState();
        return res.json({ ok: true, message: `Info akun ${name} diperbarui.`, meta });
    }
    return res.status(400).json({ ok: false, error: "Aksi tidak dikenali." });
});

// POST /api/robux/send — Round-Robin + Auto-Split + Parallel Queue (100% Pure Roblox Web API)
app.post("/api/robux/send", async (req, res) => {
    const username = String(req.body?.username || "").trim().replace(/^@/, "");
    const amount = parseInt(req.body?.amount, 10);
    const inv = req.body?.inv ? String(req.body.inv).trim() : null;
    const requestedAccount = req.body?.container ? String(req.body.container).trim() : null;
    const dryRun = Boolean(req.body?.dry_run);
    const asyncMode = Boolean(req.body?.async);
    const callbackUrl = req.body?.callback_url ? String(req.body.callback_url).trim() : DEFAULT_CALLBACK_URL;
    const autoFailover = req.body?.auto_failover !== false;
    const allowSplit = req.body?.allow_split !== false;
    const rrStartIndex = Number.isInteger(req.body?.rr_start_index) ? req.body.rr_start_index : null;

    if (!/^(?:[A-Za-z0-9_]{3,20}|roblox_user_\d{1,25})$/i.test(username)) {
        return res.status(422).json({ ok: false, error: "Format username Roblox tidak valid (3–20 karakter huruf/angka/underscore, atau roblox_user_<ID>)." });
    }
    if (!Number.isInteger(amount) || amount < MIN_ROBUX_PER_SEND || amount > 100000) {
        return res.status(422).json({ ok: false, error: "Nominal Robux harus bilangan bulat minimal 10 dan maksimal 100.000 (aturan Kirim Robux Roblox)." });
    }

    // Invoice idempotency guard: prevent double Robux transfer on HTTP timeout + retry
    if (!dryRun && inv) {
        const existingJob = state.jobs.find(
            (j) => j && !j.dry_run && j.inv === inv && ["queued", "processing", "sent", "partial_sent"].includes(j.status)
        );
        if (existingJob) {
            return res.status(200).json({
                ok: true,
                duplicate: true,
                id: existingJob.id,
                inv: existingJob.inv,
                status: existingJob.status,
                split: Boolean(existingJob.split),
                strategy: existingJob.strategy || null,
                message: `Order ${inv} sudah diproses sebelumnya (${existingJob.id}, status: ${existingJob.status}).`,
            });
        }
    }

    const orderStart = Date.now();
    const createdAtIso = new Date().toISOString();
    const parentJobId = `RBX-${Date.now().toString(36).toUpperCase()}${Math.random().toString(36).slice(2, 4).toUpperCase()}`;

    try {
        const accounts = listAccounts();
        let plan;

        if (requestedAccount) {
            if (!validateAccountName(requestedAccount)) {
                return res.status(400).json({ ok: false, error: "Nama akun tidak valid." });
            }
            const found = accounts.find((e) => e.name === requestedAccount);
            if (!found || !found.running) {
                return res.status(422).json({ ok: false, error: `Akun ${requestedAccount} tidak aktif atau cookie belum valid.` });
            }
            const av = getEffectiveBalance(found, dryRun);
            if (!dryRun && av !== null && av < amount) {
                return res.status(422).json({
                    ok: false,
                    status: "insufficient_balance",
                    error: `Kapasitas kirim ${requestedAccount} (${av} R$) kurang dari ${amount} R$.`,
                });
            }
            plan = {
                ok: true,
                strategy: "manual",
                split: false,
                rr_start: found.name,
                legs: [{
                    container: found.name,
                    preferredContainer: found.name,
                    pinned: true,
                    amount,
                }],
            };
        } else {
            const readyAccs = accounts.filter(
                (e) => e.running && e.delivery_status !== "not_logged_in" && (dryRun || (!e.monthly_limit && !e.daily_limit))
            );
            plan = planRoundRobinAllocation(readyAccs, amount, {
                dryRun,
                allowSplit,
                startOffset: rrStartIndex,
            });
            if (!plan.ok) {
                return res.status(422).json(plan);
            }
        }

        const cancelSignal = { cancelled: false, reason: null };
        const isMultiLeg = plan.legs.length > 1;

        const runLegWithFailover = async (legSpec, legIdx) => {
            const proofId = isMultiLeg ? `${parentJobId}-${legIdx + 1}` : parentJobId;
            const excluded = new Set();
            let currentSpec = { ...legSpec };
            let lastRes = null;

            for (let attempt = 0; attempt < 3; attempt++) {
                lastRes = await enqueueLeg({
                    recipient: username,
                    amount: currentSpec.amount,
                    inv,
                    dryRun,
                    proofId: attempt === 0 ? proofId : `${proofId}R${attempt}`,
                    container: currentSpec.container,
                    preferredContainer: currentSpec.preferredContainer,
                    pinned: currentSpec.pinned,
                    excluded,
                    cancelSignal,
                });

                if (lastRes.ok) return { leg: legIdx + 1, ...lastRes };

                if (lastRes.status === "user_not_found" || lastRes.status === "recipient_restricted") {
                    cancelSignal.cancelled = true;
                    cancelSignal.reason = lastRes.message;
                    return { leg: legIdx + 1, ...lastRes };
                }

                if (!autoFailover || requestedAccount || !["monthly_limit", "daily_limit", "insufficient_balance", "cookie_expired", "transfer_lock"].includes(lastRes.status)) {
                    return { leg: legIdx + 1, ...lastRes };
                }

                excluded.add(lastRes.container || currentSpec.container);
                const freshAccs = listAccounts();
                const eligibleAlts = freshAccs.filter((e) => {
                    if (!e.running || e.monthly_limit || e.daily_limit) return false;
                    if (excluded.has(e.name)) return false;
                    const av = getEffectiveBalance(e, dryRun);
                    return av === null || av >= currentSpec.amount;
                });
                const nowMs = Date.now();
                const alt =
                    eligibleAlts.find((e) => !busyAccounts.has(e.name) && getAccountCooldownRemaining(e.name, nowMs) === 0) ||
                    eligibleAlts[0] ||
                    null;

                if (!alt) return { leg: legIdx + 1, ...lastRes };
                currentSpec = {
                    container: alt.name,
                    preferredContainer: alt.name,
                    pinned: true,
                    amount: currentSpec.amount,
                };
            }

            return { leg: legIdx + 1, ...lastRes };
        };

        const executeOrder = async () => {
            const legResults = await Promise.all(plan.legs.map((leg, idx) => runLegWithFailover(leg, idx)));
            const totalDurationMs = Date.now() - orderStart;

            const proofFiles = legResults
                .filter((r) => r && r.proof_file)
                .map((r) => ({
                    leg: r.leg,
                    proof_id: r.proof_id || r.id,
                    file: r.proof_file,
                    container: r.container,
                    sender_username: r.sender_username || null,
                    amount: r.amount,
                    status: r.status,
                    source: "web_api",
                    transfer_id: r.transfer_id || null,
                }));

            const allOk = legResults.every((r) => r && r.ok);
            const anyOk = legResults.some((r) => r && r.ok);
            const deliveredAmount = legResults.reduce((s, r) => s + (r && r.ok ? (r.amount || 0) : 0), 0);

            const containersLabel = legResults.map((r) => r.container).filter(Boolean).join(" + ");
            const sendersLabel = legResults.map((r) => r.sender_username).filter(Boolean).join(" + ") || null;

            let parentStatus;
            let parentMessage;
            if (allOk) {
                parentStatus = dryRun ? "dry_run_ok" : "sent";
                if (isMultiLeg) {
                    const breakdown = legResults
                        .map((r) => `${r.container} (@${r.sender_username || "?"}) ${r.amount} R$`)
                        .join(" + ");
                    parentMessage = dryRun
                        ? `Dry-run split sukses (${legResults.length} akun): ${breakdown} → @${username} (0 Robux terpotong, ${proofFiles.length} bukti).`
                        : `Robux berhasil dikirim via split (${legResults.length} akun): ${breakdown} → @${username} (${proofFiles.length} bukti).`;
                } else {
                    parentMessage = legResults[0].message;
                }
            } else if (anyOk) {
                parentStatus = "partial_sent";
                const okPart = legResults.filter((r) => r.ok).map((r) => `${r.container}: ${r.amount} R$`).join(", ");
                const failPart = legResults.filter((r) => !r.ok).map((r) => `${r.container}: ${r.status}`).join(", ");
                parentMessage = `Pengiriman parsial (${deliveredAmount}/${amount} R$). Berhasil: [${okPart}] · Gagal: [${failPart}].`;
            } else {
                const firstFail = legResults.find((r) => r && !r.ok) || {};
                parentStatus = firstFail.status || "error";
                parentMessage = firstFail.message || "Gagal memproses pengiriman Robux.";
            }

            const singleLeg = !isMultiLeg ? legResults[0] : null;
            const parentRecord = {
                id: parentJobId,
                inv,
                strategy: plan.strategy,
                source: "web_api",
                transfer_id: singleLeg?.transfer_id || null,
                split: isMultiLeg,
                container: containersLabel || "-",
                sender_username: sendersLabel,
                recipient: username,
                amount,
                delivered_amount: dryRun ? 0 : deliveredAmount,
                dry_run: dryRun,
                status: parentStatus,
                message: parentMessage,
                balance_before: singleLeg ? singleLeg.balance_before : null,
                balance_after: singleLeg ? singleLeg.balance_after : null,
                duration_ms: totalDurationMs,
                proof_file: proofFiles[0]?.file || null,
                proof_id: proofFiles[0]?.proof_id || null,
                proof_files: proofFiles,
                legs: legResults.map((r) => ({
                    leg: r.leg,
                    proof_id: r.proof_id || r.id,
                    container: r.container,
                    sender_username: r.sender_username || null,
                    amount: r.amount,
                    source: "web_api",
                    transfer_id: r.transfer_id || null,
                    status: r.status,
                    ok: Boolean(r.ok),
                    message: r.message,
                    balance_before: r.balance_before ?? null,
                    balance_after: r.balance_after ?? null,
                    duration_ms: r.duration_ms ?? null,
                    proof_file: r.proof_file || null,
                })),
                created_at: createdAtIso,
                finished_at: new Date().toISOString(),
            };

            addJob(parentRecord);
            return { ok: allOk, parentRecord };
        };

        if (asyncMode) {
            const initialRecord = {
                id: parentJobId,
                inv,
                strategy: plan.strategy,
                source: "web_api",
                split: isMultiLeg,
                container: plan.legs.map((l) => l.container).join(" + "),
                sender_username: null,
                recipient: username,
                amount,
                delivered_amount: 0,
                dry_run: dryRun,
                status: "queued",
                message: `Pesanan masuk antrean kirim Web API (${plan.legs.length} leg).`,
                balance_before: null,
                balance_after: null,
                duration_ms: null,
                proof_file: null,
                proof_id: null,
                proof_files: [],
                legs: plan.legs.map((l, idx) => ({
                    leg: idx + 1,
                    container: l.container,
                    amount: l.amount,
                    status: "queued",
                    ok: false,
                })),
                created_at: createdAtIso,
            };
            addJob(initialRecord);

            executeOrder()
                .then(({ ok, parentRecord }) => {
                    if (callbackUrl) {
                        deliverCallback(callbackUrl, { ok, ...parentRecord }).catch(() => {});
                    }
                })
                .catch((err) => {
                    const errRecord = {
                        ...initialRecord,
                        status: "error",
                        message: err.message || "Kesalahan internal worker.",
                        duration_ms: Date.now() - orderStart,
                        finished_at: new Date().toISOString(),
                    };
                    addJob(errRecord);
                    if (callbackUrl) {
                        deliverCallback(callbackUrl, { ok: false, ...errRecord }).catch(() => {});
                    }
                });

            return res.status(202).json({ ok: true, queued: true, ...initialRecord });
        }

        const { ok: allOk, parentRecord } = await executeOrder();
        return res.status(allOk ? 200 : 422).json({ ok: allOk, ...parentRecord });
    } catch (e) {
        return res.status(500).json({ ok: false, error: e.message });
    }
});

let lastDailyResetBoundaryIso = getDailyResetWindow().startIso;

function runDailyResetWatchdog() {
    const curWin = getDailyResetWindow();
    if (curWin.startIso === lastDailyResetBoundaryIso) return;
    lastDailyResetBoundaryIso = curWin.startIso;

    let clearedAny = false;
    for (const name of getAllAccountNames()) {
        const meta = getAccountMeta(name);
        if (meta.daily_limit) {
            const flaggedAt = meta.daily_limit_at ? Date.parse(meta.daily_limit_at) : 0;
            if (!Number.isFinite(flaggedAt) || flaggedAt < curWin.startMs) {
                meta.daily_limit = false;
                meta.daily_limit_at = null;
                if (!meta.monthly_limit) meta.limit_note = null;
                clearedAny = true;
            }
        }
    }
    if (clearedAny) saveState();
    console.log(`🌅 Reset limit harian 08:00 WITA (${curWin.startIso}) — menyinkronkan ulang semua akun...`);
    refreshAllWebCookieAccounts({ maxAgeMs: 0 }).catch(() => {});
}

app.listen(PORT, HOST, () => {
    console.log(`⚡ REMIBLOX Robux Worker (Pure Web API · Reset Harian 08:00 WITA) — http://${HOST}:${PORT}`);
    if (!WORKER_SECRET) {
        console.warn("⚠️ ROBUX_WORKER_SECRET belum diset di .env.");
    }
    setInterval(runDailyResetWatchdog, 60 * 1000).unref();
});
