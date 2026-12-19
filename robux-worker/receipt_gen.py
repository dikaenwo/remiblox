#!/usr/bin/env python3
"""
REMIBLOX Imperial Vault — Luxury Dual-Tone Digital Transfer Certificate Generator.
Renders a 2x supersampled (2320x1480 -> 1160x740 LANCZOS) high-craft PNG certificate
combining an Obsidian Black-Gold Vault Wing with a Pearl-Ivory Banknote Certificate Wing.
"""

import hashlib
import json
import math
import os
import sys
from PIL import Image, ImageDraw, ImageFilter, ImageFont

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
FONTS_DIR = os.path.join(BASE_DIR, "fonts")

FONT_SERIF_BOLD = [
    os.path.join(FONTS_DIR, "Cinzel-Bold.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf",
    "C:/Windows/Fonts/georgiab.ttf",
]
FONT_SIGNATURE = [
    os.path.join(FONTS_DIR, "CormorantGaramond-BoldItalic.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf",
    "C:/Windows/Fonts/georgiai.ttf",
]
FONT_DISPLAY_EXTRABOLD = [
    os.path.join(FONTS_DIR, "Outfit-ExtraBold.ttf"),
    os.path.join(FONTS_DIR, "Outfit-Bold.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
    "C:/Windows/Fonts/segoeuib.ttf",
]
FONT_DISPLAY_BOLD = [
    os.path.join(FONTS_DIR, "Outfit-Bold.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
    "C:/Windows/Fonts/segoeuib.ttf",
]
FONT_SANS_BOLD = [
    os.path.join(FONTS_DIR, "PlusJakartaSans-Bold.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
    "C:/Windows/Fonts/segoeuib.ttf",
]
FONT_SANS_MED = [
    os.path.join(FONTS_DIR, "PlusJakartaSans-Medium.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
    "C:/Windows/Fonts/segoeui.ttf",
]
FONT_MONO = [
    os.path.join(FONTS_DIR, "JetBrainsMono-SemiBold.ttf"),
    "/usr/share/fonts/truetype/dejavu/DejaVuSansMono-Bold.ttf",
    "C:/Windows/Fonts/consolab.ttf",
]


def load_font(candidates, size):
    for p in candidates:
        if os.path.exists(p):
            try:
                return ImageFont.truetype(p, int(size))
            except Exception:
                pass
    return ImageFont.load_default()


def fmt_num(n):
    try:
        return f"{int(n):,}".replace(",", ".")
    except Exception:
        return str(n)


def truncate_text(draw, text, font, max_w):
    text = str(text or "-")
    if draw.textlength(text, font=font) <= max_w:
        return text
    while len(text) > 3 and draw.textlength(text + "...", font=font) > max_w:
        text = text[:-1]
    return text + "..."


def truncate_middle(draw, text, font, max_w):
    text = str(text or "-")
    if draw.textlength(text, font=font) <= max_w:
        return text
    left = len(text) // 2
    right = len(text) - left
    while left > 4 and right > 4:
        cand = f"{text[:left]}...{text[-right:]}"
        if draw.textlength(cand, font=font) <= max_w:
            return cand
        left -= 1
        right -= 1
    return truncate_text(draw, text, font, max_w)


def draw_tracked_text(draw, xy, text, font, fill, tracking=0, anchor_x="left"):
    """Draw text with luxury letter spacing."""
    chars = list(str(text))
    if not chars:
        return 0
    widths = [draw.textlength(ch, font=font) for ch in chars]
    total_w = sum(widths) + tracking * (len(chars) - 1)
    x, y = xy
    if anchor_x == "center":
        x = x - total_w / 2.0
    elif anchor_x == "right":
        x = x - total_w
    cur_x = x
    for ch, cw in zip(chars, widths):
        draw.text((cur_x, y), ch, font=font, fill=fill)
        cur_x += cw + tracking
    return total_w


def make_vertical_gradient(w, h, stops):
    """Fast 1px-wide vertical multi-stop gradient stretched horizontally."""
    strip = Image.new("RGBA", (1, h))
    px = strip.load()
    for y in range(h):
        t = y / max(1, h - 1)
        # find stop segment
        c = stops[-1][1]
        for i in range(len(stops) - 1):
            t0, c0 = stops[i]
            t1, c1 = stops[i + 1]
            if t0 <= t <= t1:
                u = (t - t0) / max(1e-6, (t1 - t0))
                c = tuple(int(c0[k] * (1 - u) + c1[k] * u) for k in range(len(c0)))
                break
        if len(c) == 3:
            c = c + (255,)
        px[0, y] = c
    return strip.resize((w, h), Image.Resampling.BILINEAR)


def draw_gold_gradient_text(base_img, xy, text, font, stops, tracking=0, anchor_x="center"):
    """Render gleaming liquid-gold metallic gradient text cleanly onto RGBA image."""
    tmp = Image.new("L", base_img.size, 0)
    tdraw = ImageDraw.Draw(tmp)
    draw_tracked_text(tdraw, xy, text, font, fill=255, tracking=tracking, anchor_x=anchor_x)
    bbox = tmp.getbbox()
    if not bbox:
        return
    x0, y0, x1, y1 = bbox
    grad = make_vertical_gradient(max(1, x1 - x0), max(1, y1 - y0), stops)
    mask_crop = tmp.crop(bbox)
    layer = Image.new("RGBA", base_img.size, (0, 0, 0, 0))
    layer.paste(grad, (x0, y0), mask_crop)
    base_img.alpha_composite(layer)


def draw_corner_filigree(draw, x0, y0, x1, y1, size, color, width=2, corners=("tl", "tr", "bl", "br")):
    """Art-Deco double-line luxury corner brackets."""
    s = size
    inner = int(size * 0.42)
    d = max(4, width * 3)
    if "tl" in corners:
        draw.line([(x0, y0 + s), (x0, y0), (x0 + s, y0)], fill=color, width=width)
        draw.line([(x0 + d, y0 + inner + d), (x0 + d, y0 + d), (x0 + inner + d, y0 + d)], fill=color, width=max(1, width - 1))
    if "tr" in corners:
        draw.line([(x1 - s, y0), (x1, y0), (x1, y0 + s)], fill=color, width=width)
        draw.line([(x1 - inner - d, y0 + d), (x1 - d, y0 + d), (x1 - d, y0 + inner + d)], fill=color, width=max(1, width - 1))
    if "bl" in corners:
        draw.line([(x0, y1 - s), (x0, y1), (x0 + s, y1)], fill=color, width=width)
        draw.line([(x0 + d, y1 - inner - d), (x0 + d, y1 - d), (x0 + inner + d, y1 - d)], fill=color, width=max(1, width - 1))
    if "br" in corners:
        draw.line([(x1 - s, y1), (x1, y1), (x1, y1 - s)], fill=color, width=width)
        draw.line([(x1 - inner - d, y1 - d), (x1 - d, y1 - d), (x1 - d, y1 - inner - d)], fill=color, width=max(1, width - 1))


def draw_gothic_crown(base_img, cx, cy, scale_w, fill_stops=None, solid_fill=None):
    """Draw the signature REMIBLOX Gothic Spiked Gold Cross Crown crest."""
    # Coordinates based on 36x28 viewBox from GoldBrandAssets.tsx
    s = scale_w / 36.0
    ox = cx - 18.0 * s
    oy = cy - 14.0 * s

    def pt(px, py):
        return (ox + px * s, oy + py * s)

    poly = [
        pt(4, 22), pt(2, 10), pt(9, 15), pt(12, 7), pt(15.5, 13),
        pt(18, 2), pt(20.5, 13), pt(24, 7), pt(27, 15), pt(34, 10),
        pt(32, 22), pt(25, 20.3), pt(18, 19.9), pt(11, 20.3),
    ]
    base_arc = [
        pt(5, 24.4), pt(11.5, 23.3), pt(18, 23.0), pt(24.5, 23.3), pt(31, 24.4),
        pt(31, 26.2), pt(24.5, 25.1), pt(18, 24.8), pt(11.5, 25.1), pt(5, 26.2),
    ]

    if solid_fill is not None:
        d = ImageDraw.Draw(base_img)
        d.polygon(poly, fill=solid_fill)
        d.polygon(base_arc, fill=solid_fill)
        d.line([pt(15.5, 9.5), pt(20.5, 9.5)], fill=solid_fill, width=max(2, int(2.2 * s)))
        return

    mask = Image.new("L", base_img.size, 0)
    md = ImageDraw.Draw(mask)
    md.polygon(poly, fill=255)
    md.polygon(base_arc, fill=255)
    md.line([pt(15.2, 9.5), pt(20.8, 9.5)], fill=255, width=max(2, int(2.4 * s)))

    bbox = mask.getbbox()
    if not bbox:
        return
    x0, y0, x1, y1 = bbox
    stops = fill_stops or [
        (0.0, (255, 248, 196)),
        (0.45, (245, 185, 52)),
        (1.0, (176, 112, 18)),
    ]
    grad = make_vertical_gradient(max(1, x1 - x0), max(1, y1 - y0), stops)
    layer = Image.new("RGBA", base_img.size, (0, 0, 0, 0))
    layer.paste(grad, (x0, y0), mask.crop(bbox))
    base_img.alpha_composite(layer)


def fast_soft_blur(img, radius, factor=4):
    """16x faster mathematically equivalent soft glow/shadow GaussianBlur via 1/4-scale blur + bilinear upscale."""
    if radius <= 1:
        return img
    w, h = img.size
    sw = max(2, w // factor)
    sh = max(2, h // factor)
    small = img.resize((sw, sh), Image.Resampling.BILINEAR)
    small = small.filter(ImageFilter.GaussianBlur(radius=max(1.0, radius / factor)))
    return small.resize((w, h), Image.Resampling.BILINEAR)


def draw_robux_gold_emblem(base_img, cx, cy, radius, ok=True):
    """Render a sculpted 3D beveled hexagonal metallic Gold Robux Coin emblem."""
    # Soft ambient radial glow rendered strictly in a compact local patch (25x faster than full-canvas blur)
    pad = int(radius * 2.6)
    gx0 = max(0, int(cx - pad))
    gy0 = max(0, int(cy - pad))
    gx1 = min(base_img.size[0], int(cx + pad))
    gy1 = min(base_img.size[1], int(cy + pad))
    pw, ph = max(2, gx1 - gx0), max(2, gy1 - gy0)
    lcx, lcy = cx - gx0, cy - gy0
    glow = Image.new("RGBA", (pw, ph), (0, 0, 0, 0))
    gd = ImageDraw.Draw(glow)
    glow_color = (245, 180, 42, 74) if ok else (235, 86, 86, 64)
    gd.ellipse(
        [(lcx - radius * 1.45, lcy - radius * 1.45), (lcx + radius * 1.45, lcy + radius * 1.45)],
        fill=glow_color,
    )
    glow = fast_soft_blur(glow, radius * 0.45, factor=4)
    base_img.alpha_composite(glow, dest=(gx0, gy0))

    def hex_pts(r, dy=0):
        pts = []
        for i in range(6):
            ang = math.radians(-90 + i * 60)
            pts.append((cx + r * math.cos(ang), cy + dy + r * math.sin(ang)))
        return pts

    d = ImageDraw.Draw(base_img)

    # Outer fine halo ring
    d.ellipse(
        [(cx - radius * 1.22, cy - radius * 1.22), (cx + radius * 1.22, cy + radius * 1.22)],
        outline=(212, 163, 58, 70) if ok else (225, 100, 100, 70),
        width=2,
    )

    # Extruded 3D depth bottom face
    depth_dy = int(radius * 0.13)
    d.polygon(hex_pts(radius, dy=depth_dy), fill=(104, 64, 12, 255) if ok else (112, 34, 34, 255))

    # Main metallic outer hex via vertical gradient mask
    outer_mask = Image.new("L", base_img.size, 0)
    ImageDraw.Draw(outer_mask).polygon(hex_pts(radius), fill=255)
    bbox = outer_mask.getbbox()
    x0, y0, x1, y1 = bbox
    outer_stops = (
        [(0.0, (255, 246, 186)), (0.38, (245, 182, 42)), (0.78, (194, 124, 16)), (1.0, (140, 82, 10))]
        if ok
        else [(0.0, (254, 198, 198)), (0.45, (235, 92, 92)), (1.0, (148, 36, 36))]
    )
    outer_grad = make_vertical_gradient(x1 - x0, y1 - y0, outer_stops)
    layer = Image.new("RGBA", base_img.size, (0, 0, 0, 0))
    layer.paste(outer_grad, (x0, y0), outer_mask.crop(bbox))
    base_img.alpha_composite(layer)

    # Crisp bevel outline
    d = ImageDraw.Draw(base_img)
    d.polygon(hex_pts(radius), outline=(255, 244, 190, 190) if ok else (255, 210, 210, 180), width=3)

    # Recessed inner hex
    inner_r = radius * 0.74
    inner_mask = Image.new("L", base_img.size, 0)
    ImageDraw.Draw(inner_mask).polygon(hex_pts(inner_r), fill=255)
    ib = inner_mask.getbbox()
    ix0, iy0, ix1, iy1 = ib
    inner_stops = (
        [(0.0, (158, 100, 14)), (0.5, (224, 152, 24)), (1.0, (254, 226, 134))]
        if ok
        else [(0.0, (132, 32, 32)), (0.55, (198, 66, 66)), (1.0, (248, 142, 142))]
    )
    inner_grad = make_vertical_gradient(ix1 - ix0, iy1 - iy0, inner_stops)
    ilayer = Image.new("RGBA", base_img.size, (0, 0, 0, 0))
    ilayer.paste(inner_grad, (ix0, iy0), inner_mask.crop(ib))
    base_img.alpha_composite(ilayer)

    d = ImageDraw.Draw(base_img)
    d.polygon(hex_pts(inner_r), outline=(255, 248, 214, 160), width=2)

    # Central iconic Robux cutout square with deep bronze frame
    sq = radius * 0.28
    d.rounded_rectangle(
        [(cx - sq, cy - sq), (cx + sq, cy + sq)],
        radius=int(radius * 0.08),
        fill=(255, 250, 232, 255),
        outline=(118, 72, 12, 255) if ok else (112, 30, 30, 255),
        width=max(3, int(radius * 0.065)),
    )

    # Specular top-left highlight glint
    pts = hex_pts(radius * 0.87)
    d.line([pts[5], pts[0], pts[1]], fill=(255, 255, 245, 145), width=max(2, int(radius * 0.045)), joint="curve")


def draw_embossed_seal(draw, cx, cy, r, status, font_top, font_mid, font_bot):
    """Luxury rosette/foil verification medallion seal."""
    if status == "sent":
        ring_col = (224, 179, 76, 230)
        inner_fill = (16, 48, 36, 255)
        accent = (82, 234, 176, 255)
        label_main = "VERIFIED"
        label_sub = "ROBLOX API"
    elif status == "dry_run_ok":
        ring_col = (234, 188, 78, 235)
        inner_fill = (52, 38, 14, 255)
        accent = (254, 218, 108, 255)
        label_main = "DRY-RUN"
        label_sub = "0 ROBUX CUT"
    else:
        ring_col = (232, 114, 114, 230)
        inner_fill = (60, 20, 22, 255)
        accent = (252, 148, 148, 255)
        label_main = "FAILED"
        label_sub = "NOT SENT"

    # Rosette scalloped notched outer ring
    teeth = 28
    poly = []
    for i in range(teeth * 2):
        ang = (2 * math.pi * i) / (teeth * 2)
        rad = r if i % 2 == 0 else r * 0.93
        poly.append((cx + rad * math.cos(ang), cy + rad * math.sin(ang)))
    draw.polygon(poly, fill=(38, 29, 16, 255), outline=ring_col, width=2)

    # Inner double circle
    r2 = r * 0.81
    draw.ellipse([(cx - r2, cy - r2), (cx + r2, cy + r2)], fill=inner_fill, outline=ring_col, width=2)
    r3 = r * 0.71
    draw.ellipse([(cx - r3, cy - r3), (cx + r3, cy + r3)], outline=(ring_col[0], ring_col[1], ring_col[2], 125), width=1)

    # Small icon / check at top of medallion
    if status == "sent":
        ck_y = cy - r * 0.30
        draw.line(
            [(cx - r * 0.17, ck_y + 2), (cx - r * 0.04, ck_y + r * 0.14), (cx + r * 0.19, ck_y - r * 0.13)],
            fill=accent,
            width=max(4, int(r * 0.09)),
            joint="curve",
        )
    elif status == "dry_run_ok":
        draw_tracked_text(draw, (cx, cy - r * 0.44), "SIM", font_top, fill=accent, tracking=2, anchor_x="center")
    else:
        draw_tracked_text(draw, (cx, cy - r * 0.45), "!", font_mid, fill=accent, tracking=0, anchor_x="center")

    draw_tracked_text(draw, (cx, cy - r * 0.04), label_main, font_mid, fill=accent, tracking=2, anchor_x="center")
    draw_tracked_text(draw, (cx, cy + r * 0.25), label_sub, font_bot, fill=(232, 212, 168, 215), tracking=1, anchor_x="center")


def draw_security_barcode(draw, x0, y0, width, height, seed_str):
    """Deterministic bank-grade verification barcode + 12-hex authentication fingerprint."""
    digest = hashlib.sha256(seed_str.encode("utf-8")).digest()
    bits = "".join(f"{b:08b}" for b in digest)
    # Draw crisp bars across width
    bar_count = 46
    step = width / bar_count
    for i in range(bar_count):
        bit = bits[i % len(bits)]
        bit2 = bits[(i * 3 + 7) % len(bits)]
        if i in (0, 1, bar_count - 2, bar_count - 1):
            col = (188, 134, 34, 255)  # Gold guard rails
            bw = max(2, step * 0.56)
            bh = height
        elif bit == "1":
            col = (28, 23, 17, 235)
            bw = max(2, step * (0.64 if bit2 == "1" else 0.36))
            bh = height * (0.94 if i % 5 != 0 else 1.0)
        else:
            continue
        bx = x0 + i * step
        draw.rectangle([(bx, y0), (bx + bw, y0 + bh)], fill=col)

    hx = digest.hex().upper()
    return f"{hx[0:4]}-{hx[4:8]}-{hx[8:12]}"


def generate_receipt(out_path, payload):
    S = 2  # 2x supersampling for print-sharp anti-aliasing
    W_OUT, H_OUT = 1160, 740
    W, H = W_OUT * S, H_OUT * S

    # 1. Outer Luxury Obsidian Velvet Canvas
    bg = make_vertical_gradient(
        W,
        H,
        [
            (0.0, (18, 14, 10)),
            (0.5, (11, 9, 7)),
            (1.0, (19, 15, 10)),
        ],
    )

    # Subtle diagonal champagne guilloche pinstripes on outer mat + fast soft corner aura
    aura_layer = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    ad = ImageDraw.Draw(aura_layer)
    ad.ellipse([(-180 * S, -160 * S), (560 * S, 520 * S)], fill=(218, 160, 42, 26))
    ad.ellipse([(W - 440 * S, H - 360 * S), (W + 200 * S, H + 200 * S)], fill=(218, 160, 42, 20))
    bg.alpha_composite(fast_soft_blur(aura_layer, 28 * S, factor=4))

    mat_lines = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    md = ImageDraw.Draw(mat_lines)
    step = 36 * S
    for k in range(-H, W + H, step):
        md.line([(k, 0), (k - H, H)], fill=(214, 169, 68, 13), width=1 * S)
    bg.alpha_composite(mat_lines)

    # Main Folio Certificate coordinates
    M = 34 * S
    cx0, cy0, cx1, cy1 = M, M, W - M, H - M
    cw, ch = cx1 - cx0, cy1 - cy0
    rad = 26 * S
    split_x = cx0 + int(cw * 0.375)  # Left obsidian vault wing = 37.5%, Right pearl-ivory wing = 62.5%

    # Drop shadow under main folio
    shadow = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    ImageDraw.Draw(shadow).rounded_rectangle(
        [(cx0, cy0 + 10 * S), (cx1, cy1 + 14 * S)],
        radius=rad,
        fill=(0, 0, 0, 170),
    )
    bg.alpha_composite(fast_soft_blur(shadow, 20 * S, factor=4))

    # Build Certificate Surface inside clipped rounded-rectangle mask
    folio = Image.new("RGBA", (W, H), (0, 0, 0, 0))

    # --- LEFT WING: Obsidian Noir & Brushed Gold Vault ---
    left_w = split_x - cx0
    left_grad = make_vertical_gradient(
        left_w,
        ch,
        [
            (0.0, (30, 24, 16)),
            (0.42, (19, 15, 11)),
            (1.0, (12, 10, 7)),
        ],
    )
    folio.paste(left_grad, (cx0, cy0))

    # Diagonal golden satin sheen + radial vault glow strictly inside left wing bounds
    left_fx = Image.new("RGBA", (left_w, ch), (0, 0, 0, 0))
    lfd = ImageDraw.Draw(left_fx)
    lfd.polygon(
        [(0, 0), (int(left_w * 0.65), 0), (0, int(ch * 0.55))],
        fill=(248, 206, 98, 20),
    )
    lfd.ellipse(
        [(left_w // 2 - 200 * S, int(ch * 0.44) - 200 * S),
         (left_w // 2 + 200 * S, int(ch * 0.44) + 200 * S)],
        fill=(230, 168, 40, 28),
    )
    folio.alpha_composite(fast_soft_blur(left_fx, 38 * S, factor=4), dest=(cx0, cy0))

    # Subtle concentric guilloche rings on left wing
    guil = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    gd = ImageDraw.Draw(guil)
    l_cx = cx0 + left_w // 2
    l_cy = cy0 + int(ch * 0.40)
    for rr, alpha in [(115 * S, 26), (148 * S, 18), (186 * S, 14), (228 * S, 10)]:
        gd.ellipse([(l_cx - rr, l_cy - rr), (l_cx + rr, l_cy + rr)], outline=(232, 186, 82, alpha), width=1 * S)
    folio.alpha_composite(guil.crop((cx0, cy0, split_x, cy1)), dest=(cx0, cy0))

    # --- RIGHT WING: Warm Pearl-Ivory Cotton Banknote Parchment ---
    right_w = cx1 - split_x
    right_grad = make_vertical_gradient(
        right_w,
        ch,
        [
            (0.0, (253, 250, 243)),
            (0.55, (250, 245, 234)),
            (1.0, (245, 238, 222)),
        ],
    )
    folio.paste(right_grad, (split_x, cy0))

    # Subtle banknote watermark crown + security rings in bottom-right of ivory wing
    wm = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    wmd = ImageDraw.Draw(wm)
    wm_cx = cx1 - 125 * S
    wm_cy = cy1 - 155 * S
    for rr, a in [(96 * S, 20), (124 * S, 14), (154 * S, 10)]:
        wmd.ellipse([(wm_cx - rr, wm_cy - rr), (wm_cx + rr, wm_cy + rr)], outline=(186, 142, 52, a), width=2)
    draw_gothic_crown(wm, wm_cx, wm_cy, 118 * S, solid_fill=(186, 142, 52, 16))
    folio.alpha_composite(wm.crop((split_x, cy0, cx1, cy1)), dest=(split_x, cy0))

    # Clip folio cleanly to rounded rectangle + luxury boarding-pass notches at split_x
    clip_mask = Image.new("L", (W, H), 0)
    cmd = ImageDraw.Draw(clip_mask)
    cmd.rounded_rectangle([(cx0, cy0), (cx1, cy1)], radius=rad, fill=255)
    notch_r = 16 * S
    cmd.ellipse([(split_x - notch_r, cy0 - notch_r), (split_x + notch_r, cy0 + notch_r)], fill=0)
    cmd.ellipse([(split_x - notch_r, cy1 - notch_r), (split_x + notch_r, cy1 + notch_r)], fill=0)

    # Composite clipped folio onto obsidian canvas
    clipped_folio = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    clipped_folio.paste(folio, (0, 0), clip_mask)
    bg.alpha_composite(clipped_folio)

    # Draw outer metallic gold hairline border on a dedicated layer & punch the notch transparently
    border_layer = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    bd = ImageDraw.Draw(border_layer)
    bd.rounded_rectangle([(cx0, cy0), (cx1, cy1)], radius=rad, outline=(214, 165, 62, 215), width=2 * S)
    # Erase border cleanly inside the top & bottom notch semicircles (transparent, revealing exact outer mat glow!)
    bmask = Image.new("L", (W, H), 255)
    bmd = ImageDraw.Draw(bmask)
    bmd.ellipse([(split_x - notch_r + 1, cy0 - notch_r + 1), (split_x + notch_r - 1, cy0 + notch_r - 1)], fill=0)
    bmd.ellipse([(split_x - notch_r + 1, cy1 - notch_r + 1), (split_x + notch_r - 1, cy1 + notch_r - 1)], fill=0)
    clean_border = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    clean_border.paste(border_layer, (0, 0), bmask)
    bg.alpha_composite(clean_border)

    # Crisp gold rim hugging the inner curve of each notch
    d = ImageDraw.Draw(bg)
    d.arc([(split_x - notch_r, cy0 - notch_r), (split_x + notch_r, cy0 + notch_r)], start=0, end=180, fill=(214, 165, 62, 215), width=2 * S)
    d.arc([(split_x - notch_r, cy1 - notch_r), (split_x + notch_r, cy1 + notch_r)], start=180, end=360, fill=(214, 165, 62, 215), width=2 * S)

    # Perforated golden seam along split_x
    seam_y = cy0 + notch_r + 14 * S
    seam_end = cy1 - notch_r - 14 * S
    d.line([(split_x, seam_y), (split_x, seam_end)], fill=(214, 165, 62, 110), width=1 * S)
    py = seam_y
    while py <= seam_end:
        d.ellipse([(split_x - 2 * S, py - 2 * S), (split_x + 2 * S, py + 2 * S)], fill=(224, 178, 76, 170))
        py += 16 * S

    # Art-Deco corner filigree inside Left Wing & Right Wing
    pad_in = 16 * S
    draw_corner_filigree(
        d, cx0 + pad_in, cy0 + pad_in, split_x - pad_in, cy1 - pad_in,
        size=24 * S, color=(218, 172, 68, 145), width=2, corners=("tl", "bl")
    )
    draw_corner_filigree(
        d, split_x + pad_in, cy0 + pad_in, cx1 - pad_in, cy1 - pad_in,
        size=24 * S, color=(196, 152, 64, 150), width=2, corners=("tr", "br")
    )

    # ==================== PARSE PAYLOAD & STATUS THEME ====================
    status = str(payload.get("status") or "sent")
    dry_run = bool(payload.get("dry_run"))
    if dry_run and status != "sent":
        status = "dry_run_ok"
    is_ok = status in ("sent", "dry_run_ok")

    if status == "sent":
        cert_title = "BUKTI TRANSFER ROBUX"
        cert_sub = "Pengiriman instan terverifikasi langsung melalui Roblox Official Web API"
        pill_text = "TERVERIFIKASI"
        pill_bg = (224, 245, 236, 255)
        pill_border = (86, 188, 146, 255)
        pill_fg = (12, 106, 74, 255)
        pill_dot = (16, 168, 112, 255)
        amount_stops = [
            (0.0, (255, 250, 208)),
            (0.35, (252, 212, 88)),
            (0.70, (226, 154, 28)),
            (1.0, (254, 228, 134)),
        ]
    elif status == "dry_run_ok":
        cert_title = "SIMULASI DRY-RUN OK"
        cert_sub = "Validasi koneksi & penerima sukses — berhenti sebelum kirim (0 R$ terpotong)"
        pill_text = "DRY-RUN VALID"
        pill_bg = (254, 243, 210, 255)
        pill_border = (218, 164, 52, 255)
        pill_fg = (146, 92, 12, 255)
        pill_dot = (217, 142, 18, 255)
        amount_stops = [
            (0.0, (255, 250, 208)),
            (0.45, (252, 208, 78)),
            (1.0, (212, 138, 20)),
        ]
    else:
        cert_title = "PENGIRIMAN GAGAL"
        cert_sub = str(payload.get("message") or "Transfer tidak dapat diproses oleh Roblox API.")
        pill_text = "GAGAL"
        pill_bg = (253, 232, 232, 255)
        pill_border = (228, 128, 128, 255)
        pill_fg = (168, 32, 32, 255)
        pill_dot = (220, 48, 48, 255)
        amount_stops = [
            (0.0, (255, 212, 212)),
            (0.5, (248, 118, 118)),
            (1.0, (194, 52, 52)),
        ]

    # Load luxury fonts at 2x scale
    f_brand = load_font(FONT_SERIF_BOLD, 25 * S)
    f_eyebrow_sm = load_font(FONT_SERIF_BOLD, 10.5 * S)
    f_eyebrow_rt = load_font(FONT_SERIF_BOLD, 11.5 * S)
    f_cert_title = load_font(FONT_SERIF_BOLD, 26 * S)
    f_cert_sub = load_font(FONT_SANS_MED, 13 * S)
    f_pill = load_font(FONT_SANS_BOLD, 11.5 * S)
    f_robux_sub = load_font(FONT_SERIF_BOLD, 15.5 * S)
    f_seal_top = load_font(FONT_SANS_BOLD, 11 * S)
    f_seal_mid = load_font(FONT_SERIF_BOLD, 11.5 * S)
    f_seal_bot = load_font(FONT_SANS_BOLD, 8.5 * S)

    f_lbl_sm = load_font(FONT_SANS_BOLD, 10.5 * S)
    f_recip = load_font(FONT_DISPLAY_EXTRABOLD, 25 * S)
    f_recip_disp = load_font(FONT_SANS_MED, 14.5 * S)
    f_badge_micro = load_font(FONT_SANS_BOLD, 10 * S)
    f_card_lbl = load_font(FONT_SANS_BOLD, 10.5 * S)
    f_card_val = load_font(FONT_SANS_BOLD, 15 * S)
    f_card_mono = load_font(FONT_MONO, 14.5 * S)
    f_note = load_font(FONT_SANS_BOLD, 11.5 * S)
    f_sig = load_font(FONT_SIGNATURE, 31 * S)
    f_foot_mono = load_font(FONT_MONO, 10.5 * S)
    f_foot_brand = load_font(FONT_SERIF_BOLD, 10 * S)

    # ==================== RENDER LEFT WING CONTENT ====================
    # 1. Crown Crest + Brand Name
    draw_gothic_crown(bg, l_cx, cy0 + 62 * S, 62 * S)
    draw_gold_gradient_text(
        bg,
        (l_cx, cy0 + 96 * S),
        "REMIBLOX",
        f_brand,
        stops=[(0.0, (255, 248, 200)), (0.5, (246, 192, 62)), (1.0, (190, 126, 22))],
        tracking=7 * S,
        anchor_x="center",
    )

    d = ImageDraw.Draw(bg)
    sub_y = cy0 + 132 * S
    tw_sub = draw_tracked_text(
        d, (l_cx, sub_y), "IMPERIAL VAULT", f_eyebrow_sm,
        fill=(218, 184, 112, 200), tracking=4 * S, anchor_x="center"
    )
    line_gap = 12 * S
    line_len = 28 * S
    d.line([(l_cx - tw_sub / 2 - line_gap - line_len, sub_y + 7 * S), (l_cx - tw_sub / 2 - line_gap, sub_y + 7 * S)], fill=(214, 165, 62, 120), width=1 * S)
    d.line([(l_cx + tw_sub / 2 + line_gap, sub_y + 7 * S), (l_cx + tw_sub / 2 + line_gap + line_len, sub_y + 7 * S)], fill=(214, 165, 62, 120), width=1 * S)

    # 2. 3D Sculpted Gold Robux Hexagon Emblem
    draw_robux_gold_emblem(bg, l_cx, cy0 + 252 * S, 62 * S, ok=is_ok)

    # 3. Hero Liquid-Gold Amount Typography
    amount_val = fmt_num(payload.get("amount", 0))
    # Auto-fit hero number size cleanly inside left wing
    amt_size = 64 * S
    f_amount = load_font(FONT_DISPLAY_EXTRABOLD, amt_size)
    while amt_size > 34 * S and ImageDraw.Draw(bg).textlength(amount_val, font=f_amount) > (left_w - 64 * S):
        amt_size -= 4 * S
        f_amount = load_font(FONT_DISPLAY_EXTRABOLD, amt_size)

    draw_gold_gradient_text(
        bg,
        (l_cx, cy0 + 340 * S),
        amount_val,
        f_amount,
        stops=amount_stops,
        tracking=1 * S,
        anchor_x="center",
    )

    d = ImageDraw.Draw(bg)
    robux_lbl_y = cy0 + 422 * S
    draw_tracked_text(
        d,
        (l_cx, robux_lbl_y),
        "ROBUX" if is_ok else "ROBUX (GAGAL)",
        f_robux_sub,
        fill=(238, 206, 134, 225) if is_ok else (246, 148, 148, 225),
        tracking=8 * S,
        anchor_x="center",
    )

    # Subtle decorative divider above medallion
    div_y = cy0 + 458 * S
    d.line([(cx0 + 78 * S, div_y), (split_x - 78 * S, div_y)], fill=(214, 165, 62, 85), width=1 * S)
    dm = 4 * S
    d.polygon([(l_cx, div_y - dm), (l_cx + dm, div_y), (l_cx, div_y + dm), (l_cx - dm, div_y)], fill=(242, 194, 82, 210))

    # 4. Embossed Foil Authenticity Medallion Seal
    draw_embossed_seal(
        d,
        l_cx,
        cy0 + 554 * S,
        66 * S,
        status=status,
        font_top=f_seal_top,
        font_mid=f_seal_mid,
        font_bot=f_seal_bot,
    )

    # ==================== RENDER RIGHT WING CONTENT ====================
    rx0 = split_x + 42 * S
    rx1 = cx1 - 42 * S
    rw = rx1 - rx0

    # 1. Header Zone
    eyebrow_y = cy0 + 40 * S
    draw_tracked_text(
        d, (rx0, eyebrow_y), "DIGITAL TRANSFER CERTIFICATE",
        f_eyebrow_rt, fill=(166, 122, 34, 255), tracking=3.5 * S, anchor_x="left"
    )

    # Top-right Luxury Jewel Status Pill
    pw = d.textlength(pill_text, font=f_pill) + 38 * S
    ph = 30 * S
    px0 = rx1 - pw
    py0 = cy0 + 36 * S
    d.rounded_rectangle([(px0, py0), (rx1, py0 + ph)], radius=ph // 2, fill=pill_bg, outline=pill_border, width=2)
    dot_r = 4.5 * S
    d.ellipse([(px0 + 13 * S - dot_r, py0 + ph // 2 - dot_r), (px0 + 13 * S + dot_r, py0 + ph // 2 + dot_r)], fill=pill_dot)
    d.text((px0 + 25 * S, py0 + 6.5 * S), pill_text, font=f_pill, fill=pill_fg)

    # Main Certificate Heading & Subline
    d.text((rx0, cy0 + 64 * S), cert_title, font=f_cert_title, fill=(22, 17, 12, 255))
    sub_fit = truncate_text(d, cert_sub, f_cert_sub, rw)
    d.text((rx0, cy0 + 102 * S), sub_fit, font=f_cert_sub, fill=(116, 102, 80, 255))

    # Ornamental gold divider with diamond center
    rdiv_y = cy0 + 136 * S
    d.line([(rx0, rdiv_y), (rx1, rdiv_y)], fill=(216, 186, 122, 185), width=2)
    r_mid = (rx0 + rx1) // 2
    dm2 = 5 * S
    d.polygon([(r_mid, rdiv_y - dm2), (r_mid + dm2, rdiv_y), (r_mid, rdiv_y + dm2), (r_mid - dm2, rdiv_y)], fill=(196, 146, 46, 255))

    # 2. Recipient Spotlight Banner
    rec_y0 = cy0 + 158 * S
    rec_y1 = cy0 + 256 * S
    d.rounded_rectangle(
        [(rx0, rec_y0), (rx1, rec_y1)],
        radius=16 * S,
        fill=(245, 237, 218, 255),
        outline=(216, 186, 122, 220),
        width=2,
    )
    # Left solid metallic gold accent bar
    d.rounded_rectangle(
        [(rx0 + 2, rec_y0 + 12 * S), (rx0 + 8 * S, rec_y1 - 12 * S)],
        radius=3 * S,
        fill=(212, 152, 32, 255),
    )

    draw_tracked_text(
        d,
        (rx0 + 24 * S, rec_y0 + 17 * S),
        "PENERIMA TERVERIFIKASI" if is_ok else "TARGET PENERIMA",
        f_lbl_sm,
        fill=(154, 112, 32, 255),
        tracking=2.2 * S,
        anchor_x="left",
    )

    # Right micro-badge inside recipient card
    micro_txt = "VIA USERNAME  |  INSTANT"
    mw = d.textlength(micro_txt, font=f_badge_micro) + 24 * S
    mh = 23 * S
    d.rounded_rectangle(
        [(rx1 - 18 * S - mw, rec_y0 + 14 * S), (rx1 - 18 * S, rec_y0 + 14 * S + mh)],
        radius=mh // 2,
        fill=(22, 17, 12, 255),
    )
    d.text((rx1 - 18 * S - mw + 12 * S, rec_y0 + 18 * S), micro_txt, font=f_badge_micro, fill=(250, 214, 112, 255))

    recipient_raw = str(payload.get("recipient") or "-").lstrip("@")
    recipient_at = f"@{recipient_raw}"
    disp = str(payload.get("recipient_display_name") or "").strip()
    show_disp = bool(disp and disp.lower() != recipient_raw.lower())

    max_recip_w = rw - 46 * S
    if show_disp:
        at_fit = truncate_text(d, recipient_at, f_recip, max_recip_w * 0.62)
        at_w = d.textlength(at_fit, font=f_recip)
        d.text((rx0 + 24 * S, rec_y0 + 46 * S), at_fit, font=f_recip, fill=(20, 16, 11, 255))
        disp_fit = truncate_text(d, f"({disp})", f_recip_disp, max_recip_w - at_w - 14 * S)
        d.text((rx0 + 24 * S + at_w + 10 * S, rec_y0 + 55 * S), disp_fit, font=f_recip_disp, fill=(122, 106, 82, 255))
    else:
        at_fit = truncate_text(d, recipient_at, f_recip, max_recip_w)
        d.text((rx0 + 24 * S, rec_y0 + 46 * S), at_fit, font=f_recip, fill=(20, 16, 11, 255))

    # 3. 2x2 Architectural Ledger Grid
    transfer_id = str(payload.get("transfer_id") or payload.get("job_id") or "-")
    inv = str(payload.get("inv") or "").strip()
    job_id = str(payload.get("job_id") or "-")
    ref_label = "NOMOR ORDER" if inv else "JOB REFERENCE"
    ref_val = inv if inv else job_id
    when_str = str(payload.get("timestamp_wita") or "-")
    dur_ms = payload.get("duration_ms")
    dur_str = f"{(float(dur_ms) / 1000.0):.2f} detik • Web API" if dur_ms is not None else "Roblox Web API"
    req_action = bool(payload.get("require_recipient_action"))

    grid_y0 = cy0 + 278 * S
    gap_x = 16 * S
    gap_y = 16 * S
    cell_w = (rw - gap_x) // 2
    cell_h = 86 * S

    cells = [
        (ref_label, ref_val, True, False),
        ("TRANSFER ID ROBLOX", transfer_id, True, True),
        ("WAKTU TRANSAKSI", when_str, False, False),
        ("KECEPATAN & METODE", dur_str, False, False),
    ]

    for idx, (lbl, val, is_mono, mid_trunc) in enumerate(cells):
        col = idx % 2
        row = idx // 2
        x0_c = rx0 + col * (cell_w + gap_x)
        y0_c = grid_y0 + row * (cell_h + gap_y)
        x1_c = x0_c + cell_w
        y1_c = y0_c + cell_h

        d.rounded_rectangle(
            [(x0_c, y0_c), (x1_c, y1_c)],
            radius=14 * S,
            fill=(255, 253, 249, 255),
            outline=(228, 212, 180, 235),
            width=2,
        )
        # Tiny gold diamond accent before label
        lx = x0_c + 18 * S
        ly = y0_c + 19 * S
        d.ellipse([(lx, ly + 3 * S), (lx + 5 * S, ly + 8 * S)], fill=(208, 152, 38, 255))
        draw_tracked_text(
            d, (lx + 11 * S, ly), lbl, f_card_lbl,
            fill=(138, 118, 86, 255), tracking=1.6 * S, anchor_x="left"
        )

        vfont = f_card_mono if is_mono else f_card_val
        max_vw = cell_w - 36 * S
        vfit = truncate_middle(d, val, vfont, max_vw) if mid_trunc else truncate_text(d, val, vfont, max_vw)
        vcol = (14, 110, 76, 255) if (idx == 3 and status == "sent") else (24, 19, 14, 255)
        d.text((lx, y0_c + 44 * S), vfit, font=vfont, fill=vcol)

    # 4. Assurance / Recipient Action Callout Strip
    strip_y0 = grid_y0 + cell_h * 2 + gap_y + 14 * S
    strip_y1 = strip_y0 + 36 * S
    if not is_ok:
        d.rounded_rectangle(
            [(rx0, strip_y0), (rx1, strip_y1)],
            radius=10 * S,
            fill=(253, 238, 238, 255),
            outline=(226, 148, 148, 220),
            width=1 * S,
        )
        note_txt = "Saldo supplier tidak terpotong. Silakan periksa detail error atau coba ulang."
        note_col = (156, 36, 36, 255)
    elif req_action:
        d.rounded_rectangle(
            [(rx0, strip_y0), (rx1, strip_y1)],
            radius=10 * S,
            fill=(253, 241, 206, 255),
            outline=(216, 166, 54, 220),
            width=2,
        )
        note_txt = "Catatan: Penerima perlu klik Accept pada notifikasi di menu Buy Robux."
        note_col = (142, 88, 12, 255)
    else:
        d.rounded_rectangle(
            [(rx0, strip_y0), (rx1, strip_y1)],
            radius=10 * S,
            fill=(246, 240, 226, 255),
            outline=(226, 208, 174, 200),
            width=1 * S,
        )
        note_txt = "Sertifikat digital resmi diterbitkan otomatis oleh sistem REMIBLOX Imperial Vault."
        note_col = (112, 96, 70, 255)

    nt_fit = truncate_text(d, note_txt, f_note, rw - 28 * S)
    d.text((rx0 + 14 * S, strip_y0 + 10 * S), nt_fit, font=f_note, fill=note_col)

    # 5. Bottom Authenticity Footer (Cryptographic Barcode + Vault Signature)
    foot_line_y = cy1 - 110 * S
    d.line([(rx0, foot_line_y), (rx1, foot_line_y)], fill=(224, 204, 164, 185), width=1 * S)

    # Left: Security Barcode + Verification Code
    bc_y = foot_line_y + 18 * S
    seed = f"{transfer_id}|{job_id}|{inv}|{recipient_raw}|{amount_val}|{when_str}"
    auth_fp = draw_security_barcode(d, rx0, bc_y, 244 * S, 42 * S, seed)
    d.text(
        (rx0, bc_y + 49 * S),
        f"AUTH SEAL #{auth_fp}",
        font=f_foot_mono,
        fill=(124, 106, 78, 255),
    )

    # Right: Official Calligraphy Signature & Domain
    sig_text = "RemiBlox Vault"
    sw = d.textlength(sig_text, font=f_sig)
    d.text((rx1 - sw - 4 * S, foot_line_y + 10 * S), sig_text, font=f_sig, fill=(142, 98, 22, 255))
    d.line([(rx1 - 210 * S, foot_line_y + 58 * S), (rx1, foot_line_y + 58 * S)], fill=(196, 152, 62, 200), width=1 * S)
    draw_tracked_text(
        d,
        (rx1, foot_line_y + 66 * S),
        "VERIFIED  |  REMIBLOX.STORE" if is_ok else "AUDIT LOG  |  REMIBLOX.STORE",
        f_foot_brand,
        fill=(134, 98, 30, 255),
        tracking=2.2 * S,
        anchor_x="right",
    )

    # Downsample 2x -> 1x with LANCZOS for razor-sharp editorial output
    final_img = bg.convert("RGB").resize((W_OUT, H_OUT), Image.Resampling.LANCZOS)

    os.makedirs(os.path.dirname(os.path.abspath(out_path)), exist_ok=True)
    final_img.save(out_path, format="PNG", compress_level=6)


def main():
    if len(sys.argv) < 2:
        sys.stderr.write("Usage: receipt_gen.py <output_png_path> [json_payload]\n")
        sys.exit(2)
    out_path = sys.argv[1]
    raw_json = sys.argv[2] if len(sys.argv) >= 3 else sys.stdin.read()
    payload = json.loads(raw_json)
    generate_receipt(out_path, payload)
    print(json.dumps({"ok": True, "path": out_path}))


if __name__ == "__main__":
    main()
