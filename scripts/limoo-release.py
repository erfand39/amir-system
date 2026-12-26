"""Build an account-home archive with public_html separate from private files."""
from pathlib import Path
from subprocess import check_output, run
import io
import sys
import zipfile

root = Path(__file__).resolve().parents[1]
target = Path(sys.argv[1] if len(sys.argv) > 1 else "amir-limoo.zip")
run(["npm", "run", "check:assets"], cwd=root, check=True)
files = check_output(["git", "ls-files", "-z", "--", "public", "php"], cwd=root).decode().split("\0")
extras = [
    ".env.example", "VERSION.txt", "database/health-checks.json",
    "database/01_schema.sql", "database/02_empty_store.sql", "database/09_sms.sql", "database/10_shipping.sql",
    "INSTALL-CPANEL.fa.md", "docs/LIMOO.fa.md", "docs/LAUNCH.fa.md", "docs/STORE-FEATURES.fa.md", "docs/SMS.fa.md", "docs/Vazirmatn-OFL.txt", "docs/fflate-LICENSE.txt",
]
assert "php/Operations/WebJobs.php" in files and "public/index.php" in files
buffer = io.BytesIO()
with zipfile.ZipFile(buffer, "w") as archive:
    for name in sorted(filter(None, files + extras)):
        source = root / name
        if source.is_symlink() or name.endswith((".env", ".log", ".key", ".pem", ".zip")):
            raise ValueError(name)
        data = source.read_bytes()
        if name == "public/index.php":
            marker = b"$appRoot = dirname(__DIR__);"
            if data.count(marker) != 1:
                raise ValueError("Unexpected front controller")
            data = data.replace(marker, b"define('AMIR_CPANEL_RELEASE', true);\n$appRoot = dirname(__DIR__) . '/amir-private';")
        dest = "public_html/" + name[7:] if name.startswith("public/") else "amir-private/" + name
        entry = zipfile.ZipInfo(dest)
        entry.create_system = 3
        entry.external_attr = (0o100644 if name.startswith("public/") else 0o100600) << 16
        archive.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED)
with target.open("xb") as release:
    release.write(buffer.getbuffer())
print(target)
