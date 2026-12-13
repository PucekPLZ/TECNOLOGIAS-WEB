"""Check static local navigation and files including the two shared menus."""
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlsplit
import re

root = Path("optica")
issues = []
checked = 0

class Links(HTMLParser):
    def handle_starttag(self, tag, attrs):
        global checked
        for key, value in attrs:
            if key not in ("href", "src", "action") or not value:
                continue
            url = urlsplit(value)
            if url.scheme or url.netloc:
                continue
            path = page.parent / url.path if url.path else page
            checked += 1
            if value == "#" or not path.is_file():
                issues.append((str(page), value))
            elif url.fragment and 'id="' + url.fragment + '"' not in path.read_text():
                issues.append((str(page), value))

for page in root.rglob("*.html"):
    Links().feed(page.read_text())
for image in set(re.findall(r"'(images/[^']+)'", (root/"database/seed.sql").read_text())):
    checked += 1
    if not (root/image).is_file():
        issues.append(("seed",image))
print("Local targets checked:", checked)
assert not issues, issues
