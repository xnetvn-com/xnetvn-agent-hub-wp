# Repository banner assets

## Files

| File | Role |
|---|---|
| `banner-dark.svg` | Dark-scheme SVG banner rendered at the top of `README.md`. |
| `banner-light.svg` | Light-scheme SVG banner rendered at the top of `README.md`. |
| `banner-light.png` | 1280x640 PNG render of `banner-light.svg`, kept for the manual GitHub social-preview upload described below. |

## Why `banner-light.png` is kept

`banner-light.png` is a 1280x640 PNG render of `banner-light.svg` kept in the repository for the manual GitHub social-preview upload, because the social preview accepts a raster image and not the SVG used on the rendered page.

The README top banner renders the two SVGs (`README.md:6-7`), so the PNG is not referenced by any tracked text file at the base and that absence is intentional.

The PNG is not part of the release ZIP, because `bin/build-zip.sh:15` stages an allowlist that excludes `docs/` and `.distignore:19` lists `docs`.

Whenever the displayed content of `banner-light.svg` changes, regenerate `banner-light.png` from `banner-light.svg` at 1280x640 in the same change and re-upload it through the manual social-preview step. Regenerate it with `docs/listing/banner.spec.ts` on the shared lab; the header of that file shows the command.
