"""Pre-commit: optimize images staged under docs/.

- New or changed .jpg/.jpeg/.png -> WebP (max 2048 px long side, quality 82, EXIF rotation applied),
  original removed, and every reference in docs/ text files repointed to the .webp.
- New or changed .webp larger than 2048 px -> resized in place.
Same settings the old Rust generator used.
"""
import os
import pathlib
import subprocess
import sys
import urllib.parse

MAX_DIM = 2048
QUALITY = 82
TEXT_EXT = (".html", ".css", ".js", ".json", ".xml", ".txt")

try:
    from PIL import Image, ImageOps
except ImportError:
    sys.exit("pre-commit: Pillow is needed to optimize images (pip install pillow). "
             "Skip once with: git commit --no-verify")


def git(*args):
    return subprocess.run(["git", *args], check=True, capture_output=True).stdout.decode("utf-8")


def encode(src, dst):
    with Image.open(src) as im:
        im = ImageOps.exif_transpose(im)
        im.load()
    im.thumbnail((MAX_DIM, MAX_DIM), Image.LANCZOS)
    if im.mode not in ("RGB", "RGBA"):
        im = im.convert("RGBA" if "transparency" in im.info or "A" in im.getbands() else "RGB")
    im.save(dst, "WEBP", quality=QUALITY, method=6)


def main():
    os.chdir(git("rev-parse", "--show-toplevel").strip())
    # core.quotePath off so non-ASCII names come back raw
    staged = [p for p in git("-c", "core.quotePath=false", "diff", "--cached", "--name-only",
                             "--diff-filter=AM", "-z", "--", "docs").split("\0") if p]

    renames = {}  # old file name -> new file name
    for path in staged:
        low = path.lower()
        if low.endswith((".jpg", ".jpeg", ".png")):
            src = pathlib.Path(path)
            dst = src.with_suffix(".webp")
            before = src.stat().st_size
            encode(src, dst)
            src.unlink()
            git("rm", "--cached", "-q", "--", path)
            git("add", "--", str(dst))
            renames[src.name] = dst.name
            print(f"pre-commit: {path} -> {dst.name} ({before // 1024} KB -> {dst.stat().st_size // 1024} KB)")
        elif low.endswith(".webp"):
            with Image.open(path) as im:
                too_big = max(im.size) > MAX_DIM
            if too_big:
                before = os.path.getsize(path)
                encode(path, path)
                git("add", "--", path)
                print(f"pre-commit: resized {path} ({before // 1024} KB -> {os.path.getsize(path) // 1024} KB)")

    if not renames:
        return
    # Repoint references. Every image in docs/ is WebP once this hook has run, so a name match is safe.
    pairs = []
    for old, new in renames.items():
        pairs.append((old, new))
        q_old, q_new = urllib.parse.quote(old), urllib.parse.quote(new)
        if q_old != old:
            pairs.append((q_old, q_new))
    for f in pathlib.Path("docs").rglob("*"):
        if f.suffix.lower() not in TEXT_EXT or not f.is_file():
            continue
        text = f.read_bytes().decode("utf-8", errors="surrogateescape")
        new_text = text
        for old, new in pairs:
            new_text = new_text.replace(old, new)
        if new_text != text:
            f.write_bytes(new_text.encode("utf-8", errors="surrogateescape"))
            git("add", "--", str(f))
            print(f"pre-commit: updated image links in {f.as_posix()}")


if __name__ == "__main__":
    main()
