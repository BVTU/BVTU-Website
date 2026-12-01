#!/usr/bin/env python3
"""
Test the Home Assistant scraper patterns in mountain_weather.yaml.

Checks, in order:
  1. Every pattern in PATTERNS matches the saved HTML in ./raw/ and prints the value.
  2. Negative tests: each pattern returns NO match against an empty page, the
     *other* site's page, and a copy of its own page with the target card removed.
  3. --yaml  : every regex_findall("...") literal in mountain_weather.yaml is
     byte-identical to a pattern here (and vice versa), so what was tested is
     exactly what HA runs.
  4. --ha    : renders each sensor's real value_template with Home Assistant's
     own template engine (needs `pip install homeassistant`), against the good
     HTML and against a broken page, and checks broken pages render None.
  5. --live  : re-fetches the three pages first instead of using ./raw/.

Patterns are deliberately backslash-free: Jinja string literals are run through
Python's unicode-escape decoder, which would silently turn \\b into a backspace,
\\1 into chr(1), etc. Using [0-9], [.], [^<] and an inline (?s) flag keeps the
pattern text identical in Python, Jinja and YAML.

Usage:
  python3 -I test_scrapers.py                 # offline, uses ./raw/
  python3 -I test_scrapers.py --yaml          # + cross-check the YAML
  /path/to/ha-venv/bin/python -I test_scrapers.py --yaml --ha
  python3 -I test_scrapers.py --live --yaml   # against the live sites
"""
from __future__ import annotations

import argparse
import re
import sys
import urllib.request
from datetime import datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
RAW = HERE / "raw"
YAML_FILE = HERE / "mountain_weather.yaml"

SOURCES = {
    "nordic": ("https://bvnordic.ca/", RAW / "nordic" / "index.html"),
    "hbm": ("https://www.hudsonbaymountainweather.com/", RAW / "hbm_home" / "index.html"),
}

# A number as the sites print it: optional minus, digits, optional decimals.
NUM = "-?[0-9]+(?:[.][0-9]+)?"
# "Stay inside the current HBM card": lazily consume characters, but never
# cross into the next card's header. Stops a missing field in one station's
# card from silently matching the same field in the next station's card.
IN_CARD = "(?:(?!card-header).)*?"

# --------------------------------------------------------------------------
# Patterns. Keys are the YAML sensor unique_ids. These exact strings are
# pasted into mountain_weather.yaml; --yaml verifies they still match.
# --------------------------------------------------------------------------
PATTERNS: dict[str, tuple[str, str]] = {
    # ---- Bulkley Valley Nordic Centre (bvnordic.ca, #weather_db table) ----
    "bv_nordic_updated": (
        "nordic",
        '(?s)id="weather_db".*?<td colspan="2"><b>([A-Z][a-z]{2} [0-9]{1,2}, [0-9]{1,2}:[0-9]{2} [ap]m)</b>',
    ),
    "bv_nordic_temperature": (
        "nordic",
        '(?s)<td>Temp</td>[^<]*<td>Wind Chill</td>[^<]*</tr>[^<]*<tr>[^<]*<td><b>(' + NUM + ') C</b>',
    ),
    "bv_nordic_wind_avg": (
        "nordic",
        '(?s)<td>Wind Avg</td>[^<]*<td>Wind Gust</td>[^<]*</tr>[^<]*<tr>[^<]*<td><b>(' + NUM + ') km/h',
    ),
    "bv_nordic_wind_gust": (
        "nordic",
        '(?s)<td>Wind Avg</td>[^<]*<td>Wind Gust</td>[^<]*</tr>[^<]*<tr>[^<]*<td><b>[^<]*</b></td>[^<]*<td><b>(' + NUM + ') km/h',
    ),
    "bv_nordic_precip_24h": (
        "nordic",
        '(?s)<td>24h Precip</td>[^<]*<td>Latest Precip Event</td>[^<]*</tr>[^<]*<tr>[^<]*<td><b>(' + NUM + ') mm</b>',
    ),
    # ---- Hudson Bay Mountain (hudsonbaymountainweather.com, index.php) ----
    "hbm_updated": (
        "hbm",
        "<p class='hbm-small fw-bold'[^>]*>[A-Za-z]+ ([A-Z][a-z]{2} [0-9]{1,2}, [0-9]{4} - [0-9]{1,2}:[0-9]{2} [ap]m)</p>",
    ),
    "hbm_mid_temperature": (
        "hbm",
        "(?s)>Sky Conditions</div>" + IN_CARD + "Air temp</span><span class='fs-3'><span class='fw-bolder'>(" + NUM + ")[^<]*</span>",
    ),
    "hbm_mid_wind_speed": (
        "hbm",
        "(?s)>Sky Conditions</div>" + IN_CARD + "Air temp</span>" + IN_CARD + "<span class='fs-3 fw-bolder'>(" + NUM + ")</span><span class='small'> km/h",
    ),
    "hbm_mid_wind_gust": (
        "hbm",
        "(?s)>Sky Conditions</div>" + IN_CARD + "<span class='pe-2'>Gusts</span>(" + NUM + ")<span class='small'> km/h",
    ),
    "hbm_mid_snow_since_4pm": (
        "hbm",
        "(?s)>Precipitation</div>" + IN_CARD + "since 4 pm</span><span class='fs-3 fw-bolder pe-2'>(" + NUM + ")</span><span class='small'>cm",
    ),
    "hbm_mid_snow_24h": (
        "hbm",
        "(?s)>Precipitation</div>" + IN_CARD + "last 24 hr</span><span class='fs-3 fw-bolder pe-2'>(" + NUM + ")</span><span class='small'>cm",
    ),
    "hbm_mid_snow_7d": (
        "hbm",
        "(?s)>Precipitation</div>" + IN_CARD + "Last 7 days</span>(" + NUM + ") cm",
    ),
    "hbm_mid_snow_season": (
        "hbm",
        "(?s)>Precipitation</div>" + IN_CARD + "Season total</span>(" + NUM + ") cm",
    ),
    "hbm_skyline_temperature": (
        "hbm",
        "(?s)>Skyline Chair</span><span class='ps-2 fs-3'><span class='fw-bolder'>(" + NUM + ")</span>",
    ),
    "hbm_club_temperature": (
        "hbm",
        "(?s)>Ski &amp; Board Club<span" + IN_CARD + "Air temp</span><span class='fs-3'><span class='fw-bolder'>(" + NUM + ")</span>",
    ),
    "hbm_club_updated": (
        "hbm",
        "Ski &amp; Board Club<span class='hbm-smaller ps-2'>([0-9]{1,2}:[0-9]{2} [ap]m)",
    ),
    "hbm_panorama_temperature": (
        "hbm",
        "(?s)>Top of Panorama<span" + IN_CARD + "Air temp</span><span class='fs-3'><span class='fw-bolder'>(" + NUM + ")</span>",
    ),
    "hbm_panorama_updated": (
        "hbm",
        "Top of Panorama<span class='hbm-smaller ps-2'>([0-9]{1,2}:[0-9]{2} [ap]m)",
    ),
}

# Strings that delimit each pattern's own card/table; removing that block from
# the page must make the pattern stop matching (not leak into a neighbour).
CARD_REMOVAL = {
    "nordic": [(r'<div class="databox db-row-1" id="weather_db">', r'<div class="databox db-row-1" id="conditions_db">')],
    "hbm": [
        (">Sky Conditions</div>", ">Precipitation</div>"),
        (">Precipitation</div>", "Ski &amp; Board Club<span"),
        ("Ski &amp; Board Club<span", "Top of Panorama<span"),
        ("Top of Panorama<span", "Forecast</div>"),
    ],
}


def fetch(url: str) -> str:
    req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (HomeAssistant scraper test)"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.read().decode("utf-8", errors="replace")


def first(pattern: str, html: str) -> str | None:
    """Mirror of the YAML logic: regex_findall, take [0] if any, else None."""
    m = re.findall(pattern, html)
    return m[0] if m else None


def strip_block(html: str, start: str, end: str) -> str:
    i = html.find(start)
    j = html.find(end, i + len(start)) if i >= 0 else -1
    return html if i < 0 or j < 0 else html[:i] + html[j:]


def yaml_patterns() -> list[str]:
    """Every string literal passed to regex_findall in the YAML, verbatim."""
    text = YAML_FILE.read_text(encoding="utf-8")
    out = []
    for m in re.finditer(r"""regex_findall\(\s*(["'])(.*?)\1\s*\)""", text, re.S):
        out.append(m.group(2))
    return out


def run_ha_render(pages: dict[str, str]) -> int:
    """Render the YAML's templates exactly the way HA's REST sensor does.

    Mirrors homeassistant/components/rest/sensor.py (_update_from_rest_data):
    the availability template is rendered with parse_result=True, strict=True;
    the value_template via ValueTemplate.async_render_as_value_template, which
    returns a *string* (so a template `none` arrives as "None").
    """
    import asyncio
    import yaml  # PyYAML ships with homeassistant

    from homeassistant.core import HomeAssistant
    from homeassistant.helpers.template import Template, result_as_boolean
    from homeassistant.helpers.trigger_template_entity import ValueTemplate

    cfg = yaml.safe_load(YAML_FILE.read_text(encoding="utf-8"))
    failures = 0
    broken_pages = {
        "maintenance page": "<html><body>Site under maintenance</body></html>",
        "fetch failed (value=None)": None,
    }

    async def main() -> None:
        nonlocal failures
        hass = HomeAssistant(str(HERE))
        await hass.config.async_set_time_zone("America/Vancouver")

        def render(s: dict, payload: str | None) -> tuple[bool, object]:
            avail_tpl = Template(s["availability"], hass)
            try:
                available = result_as_boolean(
                    avail_tpl.async_render({"value": payload}, parse_result=True, strict=True)
                )
            except Exception as err:  # HA treats a template error as AVAILABLE
                print(f"      availability template error -> HA would mark AVAILABLE: {err}")
                available = True
            if not available:
                return False, None
            vt = ValueTemplate(s["value_template"], hass)
            val = vt.async_render_as_value_template(f"sensor.{s['unique_id']}", {"value": payload}, None) if payload is not None else None
            return True, val

        for res in cfg["rest"]:
            site = "nordic" if "bvnordic" in res["resource"] else "hbm"
            other = "hbm" if site == "nordic" else "nordic"
            for s in res.get("sensor", []):
                ok_avail, good = render(s, pages[site])
                good_ok = ok_avail and good not in (None, "None", "")
                if s.get("device_class") == "timestamp" and good_ok:
                    from homeassistant.util import dt as dt_util
                    parsed = dt_util.parse_datetime(good)
                    good_ok = parsed is not None and parsed.tzinfo is not None
                bad_results = {name: render(s, html) for name, html in {**broken_pages, "other site's page": pages[other]}.items()}
                bad_ok = all(not a for a, _ in bad_results.values())
                if not (good_ok and bad_ok):
                    failures += 1
                bad_txt = ", ".join(f"{k}: {'unavailable' if not a else repr(v)}" for k, (a, v) in bad_results.items())
                print(f"  [{'ok ' if good_ok and bad_ok else 'FAIL'}] {s['unique_id']:<28} state={good!s:<27} | {bad_txt}")
        await hass.async_stop(force=True)

    asyncio.run(main())
    return failures


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--live", action="store_true", help="fetch the live pages instead of ./raw/")
    ap.add_argument("--yaml", action="store_true", help="cross-check patterns against mountain_weather.yaml")
    ap.add_argument("--ha", action="store_true", help="render the YAML templates with Home Assistant's engine")
    args = ap.parse_args()

    pages: dict[str, str] = {}
    for site, (url, path) in SOURCES.items():
        pages[site] = fetch(url) if args.live else path.read_text(encoding="utf-8", errors="replace")
    print(f"Source: {'LIVE' if args.live else 'saved HTML in ./raw/'}  ({datetime.now():%Y-%m-%d %H:%M})\n")

    failures = 0

    # 1. Positive extraction
    print("1. Extraction")
    for key, (site, pat) in PATTERNS.items():
        val = first(pat, pages[site])
        n = len(re.findall(pat, pages[site]))
        status = "ok " if val is not None else "FAIL"
        if val is None:
            failures += 1
        note = "" if n <= 1 else f"  (note: {n} matches, first used)"
        print(f"  [{status}] {key:<28} {site:<7} -> {val!r}{note}")
        if "\\" in pat:
            print(f"  [FAIL] {key}: pattern contains a backslash (unsafe inside a Jinja string literal)")
            failures += 1

    # 2. Negative tests
    print("\n2. Negative tests (all must be None)")
    blank = "<html><body><h1>Site under maintenance</h1></body></html>"
    for key, (site, pat) in PATTERNS.items():
        other = "hbm" if site == "nordic" else "nordic"
        results = {"blank": first(pat, blank), "other-site": first(pat, pages[other])}
        own = pages[site]
        for start, end in CARD_REMOVAL[site]:
            stripped = strip_block(own, start, end)
            # Only judge removal of the block that actually holds this match.
            m = re.search(pat, own)
            if m and own.find(start) <= m.start(1) < own.find(end, own.find(start) + len(start)):
                results["own-card-removed"] = first(pat, stripped)
        bad = {k: v for k, v in results.items() if v is not None}
        if bad:
            failures += 1
        print(f"  [{'FAIL' if bad else 'ok '}] {key:<28} {bad if bad else ', '.join(results)}")

    # 3. YAML cross-check
    if args.yaml:
        print("\n3. YAML cross-check")
        if not YAML_FILE.exists():
            print(f"  [FAIL] {YAML_FILE.name} not found")
            failures += 1
        else:
            in_yaml = yaml_patterns()
            tested = {p for _, p in PATTERNS.values()}
            missing = tested - set(in_yaml)
            untested = set(in_yaml) - tested
            for p in sorted(missing):
                print(f"  [FAIL] tested here but not in YAML: {p[:90]}...")
            for p in sorted(untested):
                print(f"  [FAIL] in YAML but not tested here: {p[:90]}...")
            failures += len(missing) + len(untested)
            if not missing and not untested:
                print(f"  [ok ] all {len(in_yaml)} regex_findall literals in the YAML are byte-identical to tested patterns")
            # Per sensor: availability AND value_template must both use the
            # pattern tested under that sensor's own unique_id.
            try:
                import yaml
            except ImportError:
                print("  [skip] PyYAML not installed; per-sensor check skipped")
            else:
                cfg = yaml.safe_load(YAML_FILE.read_text(encoding="utf-8"))
                seen = set()
                lit = re.compile(r"""regex_findall\(\s*(["'])(.*?)\1\s*\)""", re.S)
                for res in cfg["rest"]:
                    for s in res.get("sensor", []):
                        uid = s["unique_id"]
                        seen.add(uid)
                        want = PATTERNS.get(uid, (None, None))[1]
                        got_v = [m.group(2) for m in lit.finditer(s.get("value_template", ""))]
                        got_a = [m.group(2) for m in lit.finditer(s.get("availability", ""))]
                        ok = want is not None and got_v == [want] and got_a == [want]
                        if not ok:
                            failures += 1
                            print(f"  [FAIL] {uid}: availability/value_template pattern != PATTERNS['{uid}']")
                missing_sensors = set(PATTERNS) - seen
                for uid in sorted(missing_sensors):
                    print(f"  [FAIL] {uid}: tested but no sensor with that unique_id in YAML")
                failures += len(missing_sensors)
                if not missing_sensors and all(u in PATTERNS for u in seen):
                    print(f"  [ok ] all {len(seen)} sensors: availability + value_template use their own tested pattern")

    # 4. Home Assistant render
    if args.ha:
        print("\n4. Home Assistant template render (real HA Jinja engine)")
        try:
            failures += run_ha_render(pages)
        except ImportError as e:
            print(f"  [skip] homeassistant not importable ({e}); run with a venv that has it")

    print(f"\n{'ALL PASSED' if failures == 0 else f'{failures} FAILURE(S)'}")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
