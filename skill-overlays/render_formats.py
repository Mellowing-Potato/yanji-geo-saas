"""Keep independent local report formats and record why an optional export was lost."""
from __future__ import annotations

import json
import subprocess
from pathlib import Path
from typing import Any

# Only PDF may degrade in portable/sandboxed runtimes without a native PDF engine.
# Markdown, HTML, and DOCX remain strictly required across all four-format renderers.
OPTIONAL_FORMATS = ("pdf",)

NATIVE_LIBRARY_ERROR_MARKERS = (
    "cannot load library",
    "dlopen",
    "library not loaded",
    "dll load",
    "no library called",
)


def weasy_pdf(target, **source):
    from weasyprint import HTML

    HTML(**source).write_pdf(str(target))


def is_native_library_error(exc: OSError) -> bool:
    message = str(exc).lower()
    return any(marker in message for marker in NATIVE_LIBRARY_ERROR_MARKERS)


def load_format_status(source: Any) -> dict[str, Any]:
    """Read format-status data from an OutputFormats instance, dict, or output directory."""
    if source is None:
        return {}
    if isinstance(source, OutputFormats):
        return dict(source.issues)
    if isinstance(source, dict):
        return dict(source)
    status_path = Path(source)
    if status_path.is_dir():
        status_path = status_path / "format-status.json"
    if not status_path.is_file():
        return {}
    try:
        parsed = json.loads(status_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}
    return parsed if isinstance(parsed, dict) else {}


def optional_unavailable_from_status(source: Any) -> list[str]:
    """Return sorted optional format keys explicitly recorded as unavailable.

    Real export failures (status == 'failed') and required formats (.md/.html/.docx)
    are never included here and must continue failing renderer quality gates.
    """
    issues = load_format_status(source)
    return sorted(
        fmt
        for fmt in OPTIONAL_FORMATS
        if isinstance(issues.get(fmt), dict) and issues[fmt].get("status") == "unavailable"
    )


def is_optional_unavailable(source: Any, fmt: str) -> bool:
    return fmt in optional_unavailable_from_status(source)


def is_pdf_optional_unavailable(source: Any) -> bool:
    return is_optional_unavailable(source, "pdf")


class OutputFormats:
    def __init__(self, directory):
        self.directory = Path(directory).resolve()
        self.issues = {}

    def record(self, fmt, status, reason):
        self.issues[fmt] = {"status": status, "reason": reason}
        (self.directory / "format-status.json").write_text(
            json.dumps(self.issues, ensure_ascii=False), encoding="utf-8"
        )

    def is_optional_unavailable(self, fmt: str) -> bool:
        return is_optional_unavailable(self.issues, fmt)

    def optional_unavailable_formats(self) -> list[str]:
        return optional_unavailable_from_status(self.issues)

    def write(self, fmt, target, writer):
        """Only catch failures inside this format's exporter. Content validation stays outside."""
        target = Path(target)
        if not target.resolve().is_relative_to(self.directory):
            raise ValueError("Report output must stay within its directory")
        try:
            writer()
            if not target.is_file() or target.stat().st_size == 0:
                raise ValueError("No output")
            return True
        except ImportError as exc:
            module = (exc.name or "").split(".")[0]
            reason = {"weasyprint": "pdf_engine", "docx": "python_docx", "reportlab": "reportlab",
                      "markdown": "python_markdown", "bs4": "beautifulsoup", "pypdf": "pdf_reader"}.get(module, "python_dependency")
            self.record(fmt, "unavailable", reason)
        except FileNotFoundError as exc:
            missing = Path(exc.filename or "").name
            if missing in {"pandoc", "pdftoppm", "pyftsubset"}:
                self.record(fmt, "unavailable", missing)
            else:
                self.record(fmt, "failed", "export_failed")
        except OSError as exc:
            native = is_native_library_error(exc)
            self.record(fmt, "unavailable" if native else "failed", "native_library" if native else "export_failed")
        except (ValueError, RuntimeError, subprocess.SubprocessError):
            self.record(fmt, "failed", "export_failed")
        target.unlink(missing_ok=True)
        return False
