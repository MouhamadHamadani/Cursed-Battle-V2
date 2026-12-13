# Item images

How the launch catalogue's item art was produced, where it lives, and how to redo it. Context: ADR-007 §8 ("Art status") and launch-prep Phase 3b.

`scripts/item-art-manifest.json` is the source of truth (it is rewritten on every run). The tables below are a snapshot of the run on 2026-12-12.

## Convention

| Rule | Value |
|---|---|
| Format | WebP, lossy, with an alpha channel (transparent background) |
| Size | exactly 512 x 512 px (square sources are scaled; a non-square source would be contain-fitted with transparent padding) |
| Budget | 80 KB per file; quality is binary-searched per file, capped at 90 (every file fit at 90) |
| Path | `public/images/items/{slot}/{slug}.webp`, with `{slot}` one of `weapon`, `head`, `body`, `shield` |
| Slug | the **V2 item name** lowercased, every run of non-alphanumeric characters becomes one `-`, no leading/trailing `-`, ASCII only. `Ivory Aegis` becomes `ivory-aegis`, `Verdant Thorn` becomes `verdant-thorn` |
| Stored value | `items.image` holds the path **relative to `public/`**, e.g. `images/items/body/starplate.webp` (Market gets the URL from `Item::imageUrl()`, which returns `asset($image)` only when `public/{image}` is an existing file and `null` otherwise). `items.image` is `NULL` for items with no art, which shows the per-slot fallback icon |
| Linux safety | every path is lowercase, with no spaces and no trailing spaces. V1's capitalised folders, internal spaces and `Stormheart .png` are normalised away. Do not hand-add files that break this |

The slug comes from the **catalogue name, not the V1 file name**. The seven renamed rows keep their V1 picture but get the new name's slug (for example V1 `Helmets/Starshield.png` is `images/items/head/starhelm.webp`, V1 `Armors/Nightveil.png` is `images/items/body/nightmantle.webp`).

## Regenerate

The V1 originals (1080 px, 1-1.8 MB each) are never copied into this repo. The script reads them from the V1 checkout, read-only.

`<v1-checkout>` below is wherever your V1 repository lives; quote the path if it contains spaces.

```bash
# Git Bash / Linux / macOS
php -dxdebug.mode=off scripts/build-item-art "<v1-checkout>/public/images"

# check only: runs every test and encodes in memory, writes no image and no manifest
php -dxdebug.mode=off scripts/build-item-art "<v1-checkout>/public/images" --dry-run
```

```powershell
# Windows PowerShell
php -dxdebug.mode=off scripts\build-item-art "<v1-checkout>\public\images"
```

The argument is the V1 `public/images` folder (the one that contains `weapons/`). Needs PHP GD with WebP support and takes about 30 seconds. It is a one-off tool, not part of the request path, and it is idempotent on a given machine: re-running with the same inputs on the same GD/libwebp build produces byte-identical files and manifest, but a different GD/libwebp build can encode the same pixels to different bytes, so a re-run elsewhere may rewrite every file. Files under `public/images/items/` that are not in the manifest are reported as warnings and **never deleted**, so hand-made art dropped there survives a re-run.

## What the script decides

- **Body / head / shield:** the plain-named V1 file (`weapons/Armors|Helmets|Shields/<Name>.png`). It must pass the corner check: all four 16 px corners of the source are transparent (opacity at most 10%). If the plain file fails and `<Name> 2.png` passes, the alternate is used. If both fail, no image ships.
- **Weapons:** `weapons/Swords/` is never used (opaque workshop photos). Only the `weapons/Swords_old/<Name>.png` cutout is tried, and it is accepted only if it has real alpha, its subject bounding box touches at most one canvas edge, and that bounding box covers at least 40% of the canvas area. "Subject" means pixels above 10% opacity. The 40% test is on the **bounding box area**, not on painted pixels: a sword is a thin diagonal, so its painted pixels are only 9-19% of the canvas even when it fills the frame nicely.
- **Duplicates:** the md5 of every chosen source is compared. If two items would share one byte-identical source, **all** members are skipped, because two different items must not show the same picture.
- No automatic cropping or re-centring: the V1 composition is preserved, so some subjects (Nightmantle, Silentwrap, Shadowstrike) sit smaller in the frame than others.

## Decisions on the day

- **Soulwarden uses the alternate.** The plain `Helmets/Soulwarden.png` fails the corner check (opaque bottom-left and bottom-right corners: the picture is a helmet-and-shoulders bust that runs off the bottom of the canvas rather than a clean cutout). `Helmets/Soulwarden 2.png` passes the corner check and is a clean cutout, so it was used. This is the one deviation from the plan's "use the plain-named file". Recorded in the manifest `note` field.
- No other item failed the corner check. `Starshield 2` and `Thunderguard 2` were not needed: the plain files are clean, and those plain files serve Starhelm (head) and Thunderhelm (head).
- **Emberwing and Serpentine ship nothing.** Their `Swords_old` cutouts are byte-identical (md5 `5eac1710635b70f8f11cfe13b89ada2e`).
- **Ashenblade and Thunderclaw ship nothing.** Their cutouts are cropped off two canvas edges.

## Items with art (76)

Sizes are final file sizes. Total 2,919,604 bytes (2.78 MiB), largest file 65,680 bytes (64.1 KB), all at quality 90.

### Body (20 shipped)

| Item | Image | Size | V1 source |
|---|---|---|---|
| Blazeguard | `images/items/body/blazeguard.webp` | 57.9 KB | `weapons/Armors/Blazeguard.png` |
| Bloodguard | `images/items/body/bloodguard.webp` | 51.4 KB | `weapons/Armors/Bloodguard.png` |
| Earthplate | `images/items/body/earthplate.webp` | 51.4 KB | `weapons/Armors/Earthplate.png` |
| Flameheart | `images/items/body/flameheart.webp` | 46.5 KB | `weapons/Armors/Flameheart.png` |
| Frostplate | `images/items/body/frostplate.webp` | 54.9 KB | `weapons/Armors/Frostplate.png` |
| Galemail | `images/items/body/galemail.webp` | 58.1 KB | `weapons/Armors/Galemail.png` |
| Ivory Aegis | `images/items/body/ivory-aegis.webp` | 54.5 KB | `weapons/Armors/Ivory Aegis.png` |
| Nightmantle | `images/items/body/nightmantle.webp` | 12.4 KB | `weapons/Armors/Nightveil.png` |
| Radiantscale | `images/items/body/radiantscale.webp` | 54.9 KB | `weapons/Armors/Radiantscale.png` |
| Ravenplate | `images/items/body/ravenplate.webp` | 57.4 KB | `weapons/Armors/Ravenplate.png` |
| Shadowcloak | `images/items/body/shadowcloak.webp` | 20.7 KB | `weapons/Armors/Shadowcloak.png` |
| Silentwrap | `images/items/body/silentwrap.webp` | 23.8 KB | `weapons/Armors/Silentwrap.png` |
| Skyplate | `images/items/body/skyplate.webp` | 57.8 KB | `weapons/Armors/Skyplate.png` |
| Soulguard | `images/items/body/soulguard.webp` | 34.3 KB | `weapons/Armors/Soulguard.png` |
| Spectreweave | `images/items/body/spectreweave.webp` | 43.8 KB | `weapons/Armors/Spectreweave.png` |
| Starplate | `images/items/body/starplate.webp` | 57.8 KB | `weapons/Armors/Starplate.png` |
| Stormshell | `images/items/body/stormshell.webp` | 56.9 KB | `weapons/Armors/Stormshell.png` |
| Thundermail | `images/items/body/thundermail.webp` | 47.2 KB | `weapons/Armors/Thundermail.png` |
| Tideplate | `images/items/body/tideplate.webp` | 45.3 KB | `weapons/Armors/Tideplate.png` |
| Verdant Shell | `images/items/body/verdant-shell.webp` | 60.9 KB | `weapons/Armors/Verdant Shell.png` |

### Head (20 shipped)

| Item | Image | Size | V1 source |
|---|---|---|---|
| Aegislight | `images/items/head/aegislight.webp` | 41.7 KB | `weapons/Helmets/Aegislight.png` |
| Blazecrest | `images/items/head/blazecrest.webp` | 35.0 KB | `weapons/Helmets/Blazeguard.png` |
| Bloodhelm | `images/items/head/bloodhelm.webp` | 35.4 KB | `weapons/Helmets/Bloodguard.png` |
| Earthstone | `images/items/head/earthstone.webp` | 40.9 KB | `weapons/Helmets/Earthstone.png` |
| Flamebourne | `images/items/head/flamebourne.webp` | 35.5 KB | `weapons/Helmets/Flamebourne.png` |
| Frostpeak | `images/items/head/frostpeak.webp` | 48.2 KB | `weapons/Helmets/Frostpeak.png` |
| Galeforce | `images/items/head/galeforce.webp` | 51.5 KB | `weapons/Helmets/Galeforce.png` |
| Ivory Crown | `images/items/head/ivory-crown.webp` | 21.3 KB | `weapons/Helmets/Ivory Crown.png` |
| Nightveil | `images/items/head/nightveil.webp` | 14.2 KB | `weapons/Helmets/Nightveil.png` |
| Ravencrest | `images/items/head/ravencrest.webp` | 61.1 KB | `weapons/Helmets/Ravencrest.png` |
| Shadowmask | `images/items/head/shadowmask.webp` | 14.2 KB | `weapons/Helmets/Shadowmask.png` |
| Silentshroud | `images/items/head/silentshroud.webp` | 17.7 KB | `weapons/Helmets/Silentshroud.png` |
| Skycrest | `images/items/head/skycrest.webp` | 42.2 KB | `weapons/Helmets/Skyward.png` |
| Soulwarden | `images/items/head/soulwarden.webp` | 14.9 KB | `weapons/Helmets/Soulwarden 2.png` |
| Spectregaze | `images/items/head/spectregaze.webp` | 28.6 KB | `weapons/Helmets/Spectregaze.png` |
| Starhelm | `images/items/head/starhelm.webp` | 52.6 KB | `weapons/Helmets/Starshield.png` |
| Stormcrest | `images/items/head/stormcrest.webp` | 32.6 KB | `weapons/Helmets/Stormcrest.png` |
| Thunderhelm | `images/items/head/thunderhelm.webp` | 45.2 KB | `weapons/Helmets/Thunderguard.png` |
| Tidecaller | `images/items/head/tidecaller.webp` | 34.4 KB | `weapons/Helmets/Tidecaller.png` |
| Verdant Helm | `images/items/head/verdant-helm.webp` | 44.3 KB | `weapons/Helmets/Verdant Helm.png` |

### Shield (20 shipped)

| Item | Image | Size | V1 source |
|---|---|---|---|
| Blazebarrier | `images/items/shield/blazebarrier.webp` | 41.1 KB | `weapons/Shields/Blazebarrier.png` |
| Bloodwarden | `images/items/shield/bloodwarden.webp` | 50.1 KB | `weapons/Shields/Bloodwarden.png` |
| Earthbulwark | `images/items/shield/earthbulwark.webp` | 37.0 KB | `weapons/Shields/Earthbulwark.png` |
| Flameguard | `images/items/shield/flameguard.webp` | 48.0 KB | `weapons/Shields/Flameguard.png` |
| Frostbarrier | `images/items/shield/frostbarrier.webp` | 60.4 KB | `weapons/Shields/Frostbarrier.png` |
| Galeward | `images/items/shield/galeward.webp` | 49.0 KB | `weapons/Shields/Galeward.png` |
| Ivory Bastion | `images/items/shield/ivory-bastion.webp` | 31.7 KB | `weapons/Shields/Ivory Bastion.png` |
| Lightaegis | `images/items/shield/lightaegis.webp` | 49.3 KB | `weapons/Shields/Lightaegis.png` |
| Nightward | `images/items/shield/nightward.webp` | 11.2 KB | `weapons/Shields/Nightveil.png` |
| Ravenwall | `images/items/shield/ravenwall.webp` | 58.2 KB | `weapons/Shields/Ravenwall.png` |
| Shadowbuckler | `images/items/shield/shadowbuckler.webp` | 20.8 KB | `weapons/Shields/Shadowbuckler.png` |
| Silentward | `images/items/shield/silentward.webp` | 50.4 KB | `weapons/Shields/Silentward.png` |
| Skyward | `images/items/shield/skyward.webp` | 44.9 KB | `weapons/Shields/Skyward.png` |
| Soulward | `images/items/shield/soulward.webp` | 31.6 KB | `weapons/Shields/Soulward.png` |
| Spectrewall | `images/items/shield/spectrewall.webp` | 25.2 KB | `weapons/Shields/Spectrewall.png` |
| Starshield | `images/items/shield/starshield.webp` | 64.1 KB | `weapons/Shields/Starshield.png` |
| Stormwall | `images/items/shield/stormwall.webp` | 43.3 KB | `weapons/Shields/Stormwall.png` |
| Thunderguard | `images/items/shield/thunderguard.webp` | 31.9 KB | `weapons/Shields/Thunderguard.png` |
| Tidebreaker | `images/items/shield/tidebreaker.webp` | 46.8 KB | `weapons/Shields/Tidebreaker.png` |
| Verdant Bulwark | `images/items/shield/verdant-bulwark.webp` | 59.8 KB | `weapons/Shields/Verdant Bulwark.png` |

### Weapon (16 shipped)

| Item | Image | Size | V1 source |
|---|---|---|---|
| Ancientspire | `images/items/weapon/ancientspire.webp` | 23.8 KB | `weapons/Swords_old/Ancientspire.png` |
| Azuretide | `images/items/weapon/azuretide.webp` | 30.6 KB | `weapons/Swords_old/Azuretide.png` |
| Bloodmoon | `images/items/weapon/bloodmoon.webp` | 20.6 KB | `weapons/Swords_old/Bloodmoon.png` |
| Celestial Edge | `images/items/weapon/celestial-edge.webp` | 25.0 KB | `weapons/Swords_old/Celestial Edge.png` |
| Duskbringer | `images/items/weapon/duskbringer.webp` | 18.6 KB | `weapons/Swords_old/Duskbringer.png` |
| Ebonfire | `images/items/weapon/ebonfire.webp` | 15.1 KB | `weapons/Swords_old/Ebonfire.png` |
| Echofrost | `images/items/weapon/echofrost.webp` | 25.4 KB | `weapons/Swords_old/Echofrost.png` |
| Frostbite | `images/items/weapon/frostbite.webp` | 20.9 KB | `weapons/Swords_old/Frostbite.png` |
| Grimtalon | `images/items/weapon/grimtalon.webp` | 24.7 KB | `weapons/Swords_old/Grimtalon.png` |
| Quicksilver | `images/items/weapon/quicksilver.webp` | 21.9 KB | `weapons/Swords_old/Quicksilver.png` |
| Shadowstrike | `images/items/weapon/shadowstrike.webp` | 11.5 KB | `weapons/Swords_old/Shadowstrike.png` |
| Soulrender | `images/items/weapon/soulrender.webp` | 11.7 KB | `weapons/Swords_old/Soulrender.png` |
| Starfall | `images/items/weapon/starfall.webp` | 13.9 KB | `weapons/Swords_old/Starfall.png` |
| Stormheart | `images/items/weapon/stormheart.webp` | 21.0 KB | `weapons/Swords_old/Stormheart.png` |
| Verdant Thorn | `images/items/weapon/verdant-thorn.webp` | 28.1 KB | `weapons/Swords_old/Verdant Thorn.png` |
| Vortexsteel | `images/items/weapon/vortexsteel.webp` | 23.8 KB | `weapons/Swords_old/Vortexsteel.png` |


## Items still on the fallback icon (`items.image` = NULL)

### Catalogue items skipped by the script (4)

| Item | Slot | Reason |
|---|---|---|
| Ashenblade | weapon | `Swords_old/Ashenblade.png` subject touches 2 canvas edges (max 1) |
| Thunderclaw | weapon | `Swords_old/Thunderclaw.png` subject touches 2 canvas edges (max 1) |
| Emberwing | weapon | `Swords_old/Emberwing.png` is byte-identical to Serpentine's cutout |
| Serpentine | weapon | `Swords_old/Serpentine.png` is byte-identical to Emberwing's cutout |

`Swords_old/Thunderclaw 2.png` and `Thunderclaw 3.png` exist as alternates and were **not** tried: the plan and this script only consider the plain-named cutout. Same for the `Swords/` photos of these four swords. Say so if you want them evaluated.

### The 11 starter items (no V1 art, not in the catalogue)

Rusty Dagger, Iron Sword, Cursed Blade, Ashen Scimitar, Tidebound Axe (weapon); Bone Shield, Oaken Buckler (shield); Padded Coif, Grave Warden Helm (head); Leather Vest, Plate Armor (body). They have no art and stay on the slot fallback icon. They are not in the manifest, which covers the 80 catalogue items only.

## Adding or replacing art later

1. Produce a 512 x 512 transparent WebP under 80 KB (or add the source to V1 and re-run the script).
2. Save it as `public/images/items/{slot}/{slug}.webp` following the slug rule above (lowercase, hyphens, no spaces).
3. Set that item's `image` in the seed data to `images/items/{slot}/{slug}.webp`.

Art generation is a separate task from this pipeline; the script only resizes and converts existing V1 files.
