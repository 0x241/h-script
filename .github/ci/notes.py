"""Build the public release body from reviewed, version-specific copy."""
import re
from pathlib import Path


def render(root):
    def read_version(name):
        value = (root / name).read_text(encoding="utf-8").strip()
        if not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+", value):
            raise ValueError(f"Invalid {name}")
        return value

    version = read_version("VERSION")
    schema = read_version("SCHEMA_VERSION")
    path = root / ".github" / "releases" / f"{version}.md"
    if path.is_symlink() or not path.is_file():
        raise ValueError(f"Missing release notes for {version}")
    body = path.read_text(encoding="utf-8").strip()
    if re.findall(r"^## .+$", body, re.M) != ["## English", "## Русский"]:
        raise ValueError("Expected English and Russian sections in that order")
    en, ru = body.removeprefix("## English").split("\n## Русский\n", 1)
    for section, letters in [(en, "[A-Za-z]"), (ru, "[А-Яа-яЁё]")]:
        if not re.search(letters, section.replace(f"H-Script {version}", "")) or f"H-Script {version}" not in section:
            raise ValueError("Translate both summaries and match VERSION")
    if re.search(r"(?i)/Users/|/home/|file://|\b(?:TODO|TBD|FIXME)\b", body):
        raise ValueError("Remove private paths or placeholders from release notes")
    archive = f"h-script-{version}-shared-hosting.tar.gz"
    result = f"""**H-Script {version}** · Schema / Схема `{schema}`

{body}

---

## Downloads / Загрузки

| Package / Пакет | File or image / Файл или образ |
| --- | --- |
| Shared hosting / Виртуальный хостинг | [`{archive}`](https://github.com/0x241/h-script/releases/download/v{version}/{archive}) |
| [Docker Hub](https://hub.docker.com/r/0x241/h-script) | `docker.io/0x241/h-script:{version}` |
| GHCR | `ghcr.io/0x241/h-script:{version}` |

Verify the archive against `SHA256SUMS` and its Sigstore bundle before installation. Signed build reports are in `release-evidence.tar.gz`.

Перед установкой сверьте архив с `SHA256SUMS` и проверьте его подпись Sigstore. Подписанные отчёты сборки находятся в `release-evidence.tar.gz`."""
    if len(result.encode()) > 60000:
        raise ValueError("Release description too long")
    return result


if __name__ == "__main__":
    print(render(Path(__file__).resolve().parents[2]))
