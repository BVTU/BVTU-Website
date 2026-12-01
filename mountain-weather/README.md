# Mountain weather for the 7" ESPHome display

| File | What it is |
|---|---|
| `mountain_weather.yaml` | HA package: REST scrapers for bvnordic.ca (600 s) and hudsonbaymountainweather.com (1800 s), 18 sensors |
| `mountain_weather_wu.yaml` | HA package: alternate Weather Underground API source for Nordic (IBRITISH452) and HBM mid-mountain (IBCSMITH2) |
| `secrets.yaml.example` | The two WU URLs to put in your HA `secrets.yaml` once you have the club's key |
| `display_sensors.yaml` | ESPHome package: HA entities, fonts, clock, 800x480 display lambda with STALE flags |
| `display_preview.png` | The lambda rendered by an actual ESPHome host build (sample values; HBM forced stale) |
| `test_scrapers.py` | Pattern tests + YAML cross-check + render through HA's own template engine |
| `raw/` | HTML/robots.txt as fetched 2026-11-30 21:42 BC time (test fixtures) + WU screenshots |

## Install

HA: enable packages (`homeassistant: packages: !include_dir_named packages`), copy
`mountain_weather.yaml` into `config/packages/`, restart.

ESPHome device YAML:

```yaml
packages:
  weather: !include display_sensors.yaml
api:
  encryption:
    key: !secret api_key
display:
  - id: weather_display      # required id; the package !extends it with the lambda
    platform: ...            # your panel's driver and pins
```

## Entity IDs created

`sensor.bv_nordic_temperature`, `_wind_average`, `_wind_gust`, `_precipitation_24h`, `_updated`;
`sensor.hbm_mid_temperature`, `hbm_mid_wind_speed`, `hbm_mid_wind_gust`, `hbm_snow_since_4pm`,
`hbm_snow_24h`, `hbm_snow_7_days`, `hbm_snow_season_total`, `hbm_updated`,
`hbm_skyline_chair_temperature`, `hbm_ski_club_temperature`, `hbm_ski_club_updated`,
`hbm_top_of_panorama_temperature`, `hbm_top_of_panorama_updated`.

## Re-testing after a site change

```bash
python3 -I test_scrapers.py --live --yaml          # fetch live pages, test patterns, check YAML matches
# with a venv that has `pip install homeassistant`:
ha-venv/bin/python -I test_scrapers.py --live --yaml --ha
```

Patterns live in `PATTERNS` in `test_scrapers.py`. If you change one, paste the identical
string into both the `availability:` and `value_template:` of that sensor; `--yaml` fails
if any of the three copies differ. Keep patterns backslash-free (see the YAML header).
