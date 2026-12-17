# Amber's Website

Static website for Amber Techel Arts Talents & Entertainment, live at https://4ambertechel.com.

- The site is the `docs/` folder: plain HTML, CSS and images, no build step.
- Preview locally: `python -m http.server -d docs 8000`
- Pushing `main` deploys `docs/` to Hostinger (see `hooks/pre-push` and `CLAUDE.md`).

The old Rust generator and templates are kept at git tag `rust-generator`.

//TODO force images to stay within panel,
//TODO force images to retain aspect ratio
//TODO load 3 images per row on desktop and 2 images per row on mobile
