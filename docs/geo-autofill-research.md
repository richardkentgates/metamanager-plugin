# Geo metadata autofill — research and finish plan (2027-01-01)

User directive (2027-01-01): "today I will be switching the Google Maps API credential
restrictions to IP based so we can finish the geo metadata autofill logic."
Research only — no code changes yet. All findings verified in code 2027-01-01.

## 1. What exists today

Three geocoding paths, all in this plugin, all calling the Google Maps Geocoding API
(`https://maps.googleapis.com/maps/api/geocode/json`). The key lives in the business
profile (`mm_meta_business` option → `google_maps_api_key`; admin UI: Settings →
Business Profile → "Google Maps API Key", help text: "Coordinates are derived
automatically from the business address using the Google Maps Geocoding API").

### 1.1 Business address → lat/lng auto-derive
`MM_Site_Settings::save_business()` (`includes/metadata/class-mm-site-settings.php:116–151`).
On business-profile save: when a street address is present and (coordinates are missing
OR the address changed) → geocode the address → fill `lat`/`lng`. Fires
`mm_geocode_success` / `mm_geocode_failed` actions.

**Silent fallback present:** if no key is set or the Google call fails, it falls back to
OpenStreetMap Nominatim (`geocode_nominatim()`, same file). This contradicts the
workspace no-fallbacks rule (rule 18: missing configuration must fail loudly) — see
open decision D1.

### 1.2 Image GPS → City/State/Country reverse-geocode
`MM_Media_Service::geocode()` (`includes/class-mm-media-service.php:371–443`) +
`MM_Site_Settings::reverse_geocode()` (same settings file, parses `address_components`
→ `locality`/`administrative_area_level_3` → city, `administrative_area_level_1` → state
short name, `country` → country short name).

Behaviour: for each image attachment with EXIF GPS (`wp_get_attachment_metadata()['image_meta']`),
reverse-geocode and fill **only empty** city/state/country fields (never overwrites), then
queue a metadata sync (`MM_Job_Queue::enqueue_all_sizes`) so the values reach the file.

Surfaces (all live today):
- Admin Media bulk action "Geocode Addresses" (`wp_ajax_mm_op_geocode`, `class-mm-admin.php:1923`)
- WP-CLI: `wp metamanager geocode <ids|all>` (`class-mm-cli.php:582`)
- AI ability `metamanager/geocode-images` (`class-mm-abilities.php:1106`)
- MCP tool `metamanager/geocode-images` (`class-mm-mcp-server.php:27`)

### 1.3 Contact-page coordinates
`MM_Mod_Business_Contact::geocode_address()` (`includes/metadata/modules/class-mm-mod-business-contact.php:520`)
— the same address→lat/lng derivation feeding the ContactPage schema and `geo:` map links.

### 1.4 Related open item (add-on)
`metamanager-local-business/ROADMAP.md` → Open → "Geocoding assist — paste an address →
fill lat/lng (the field set already carries both; a lookup helper is a UX convenience)".

### 1.5 Tests that already exist
- `tests/Unit/Test_MM_Geocode_Unit.php` — reverse_geocode contract: no key → false;
  fills empty fields; never overwrites; skips images without GPS; CLI/ability require key.
- `tests/Integration/Test_MM_Media_Service.php` (geocode section) — no key → error.

### 1.6 Public marketing claims
`metamanager-site` advertises "Geolocation automations (Google Geocoding API)" and
"Geocode: reverse-geocodes GPS to City/State/Country" — the feature is publicized;
finishing the logic makes the marketing true end-to-end.

## 2. The credential change and what it unblocks

All Google calls are **server-side** (`wp_remote_get` from each site's PHP). Every call
currently sends `Referer: home_url()` — a workaround for keys restricted by HTTP
referrer. Server-side calls are exactly what **IP-restricted** keys authorize, which is
the change the user is making.

**Dependency to verify with the user:** the key's IP allowlist must contain the public IP
of every fleet server that will geocode (the 21 hosts in the workspace AGENTS.md fleet
table — including Express Training `34.30.131.101`). GCP recycles IPs on VM re-creation —
the allowlist needs updating whenever a host is rebuilt. The user said "the Google Maps
API credential" (singular) — current understanding: one shared key across the fleet,
entered per site in Business Profile (like the email standard's universal password;
contrast: Gemini keys are per-site per AI-INTEGRATION-GUIDE — confirm the intent).

## 3. Finish plan (proposed — no code until approved)

| # | Step | Notes |
|---|------|-------|
| F1 | Verify all three paths end-to-end on PEO after the credential switch | business save derives lat/lng; bulk Geocode Addresses fills fields on geotagged images; CLI; AI ability. Existing unit/integration tests extended with a live-credential check on PEO. |
| F2 | **Decision D1 — Nominatim fallback** | Rule 18 says missing config must fail loudly. Options: (a) remove the fallback → geocoding fails loud without a key (recommended, consistent with house rules); (b) keep Nominatim but as an explicit opt-in setting. |
| F3 | Referer header workaround | Harmless with IP restrictions — simplify or keep (trivial, fold into F1 if touching the code). |
| F4 | Key rollout | Enter the key in Business Profile on each fleet site (manual per site today, like Gemini keys). Decide: manual per site vs a GCM/config mechanism (would be new GCM work). |
| F5 | Add-on "Geocoding assist" | Paste address → fill lat/lng in the Local Business listing metabox (`metamanager-local-business`) — optional scope, its own roadmap item. |
| F6 | Failure surfacing (optional hardening) | Today geocode failures fire `mm_geocode_failed` / return errors in result arrays but surface almost nothing in the UI; consider an admin notice / CLI warning. |

## 4. Open decisions for the user

- **D1:** Nominatim fallback — remove (fail loud) or keep as explicit setting?
- **D2:** One shared Google Maps key for the whole fleet, or per-site keys?
- **D3:** Is the add-on "Geocoding assist" (F5) part of "finish the geo metadata autofill logic", or separate?
- **D4:** Key entry mechanism — manual per site (current) or build it into GCM config?
