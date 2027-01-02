"""Opens a pull request for each framework that has a release this package doesn't use yet.

Laravel Rust (crates.io), Laravel Go (the Go proxy), Laravel (Packagist) and PHP (php.net). Each gets its own
branch, updates/<name>, and pull request. The same file is in laravel-harmony and laravel-harmony-modules: it
changes only the files that the repository has.

    python3 -I .github/framework-updates.py          # open or update the pull requests
    python3 -I .github/framework-updates.py --check  # only print what is behind

The workflow framework-updates.yml runs it each Monday with GH_TOKEN set. START_TESTS=1 starts the tests on
each branch, for when GH_TOKEN is GitHub's own token, whose pushes start no workflows.
"""

import json
import os
import re
import subprocess
import sys
import urllib.request
from pathlib import Path

BASE = "origin/" + os.environ.get("BASE_BRANCH", "main")
BOT = ("github-actions[bot]", "41898282+github-actions[bot]@users.noreply.github.com")


def get(url):
    request = urllib.request.Request(url, headers={"User-Agent": "framework-updates"})
    with urllib.request.urlopen(request, timeout=30) as response:
        return json.load(response)


def run(*command, cwd="."):
    print("+", " ".join(command), f"(in {cwd})" if cwd != "." else "", flush=True)
    subprocess.run(command, cwd=cwd, check=True)


def output(*command):
    return subprocess.run(command, check=True, capture_output=True, text=True).stdout.strip()


def edit(path, pattern, replacement, flags=re.M):
    """Replaces every match in the file, if the repository has it."""
    file = Path(path)
    if file.is_file():
        text = file.read_text()
        file.write_text(re.sub(pattern, replacement, text, flags=flags))


def existing(*paths):
    return [path for path in paths if Path(path).exists()]


def caret(version):
    """The Cargo requirement for a release: 0.8.1 -> 0.8, 1.4.0 -> 1.4."""
    return ".".join(version.split(".")[:2])


def same_range(requirement, version):
    parts = requirement.split(".")
    keep = next((i for i, part in enumerate(parts) if part != "0"), len(parts) - 1) + 1
    return version.split(".")[:keep] == parts[:keep]


def vendor():
    """laravel-harmony's e2e Rust and Go manifests point into e2e/app/vendor."""
    if Path("e2e/app/composer.json").is_file() and not Path("e2e/app/vendor").is_dir():
        run("composer", "install", "--no-interaction", "--no-progress", "--working-dir", "e2e/app")


class LaravelRust:
    key, name = "laravel-rust", "Laravel Rust"
    manifests = [
        "rust/Cargo.toml",
        "e2e/rust-app/Cargo.toml",
        "e2e/app/Modules/.runtime/rust/Cargo.toml",
        "e2e/app/Modules/Payments/Cargo.toml",
        "e2e/app/Modules/Refunds/Cargo.toml",
    ]

    def current(self):
        return re.search(r'^laravel-rust = \{ version = "([0-9.]+)"', Path("rust/Cargo.toml").read_text(), re.M)[1]

    def newest(self):
        return get("https://crates.io/api/v1/crates/laravel-rust")["crate"]["max_stable_version"]

    def behind(self, current, newest):
        return not same_range(current, newest)

    def apply(self, newest):
        wanted = caret(newest)
        for manifest in self.manifests:
            edit(manifest, r'^(laravel-rust = \{ version = ")[^"]+(")', rf"\g<1>{wanted}\g<2>")
        for path in ["config/config.php", "docs/src/content/docs/reference/configuration.md"]:
            edit(path, r"('laravel-rust' => ')[^']+(')", rf"\g<1>{wanted}\g<2>")
        edit("src/Support/Versions.php", r"(DEFAULTS = \[[^\]]*'laravel-rust' => ')[^']+(')", rf"\g<1>{wanted}\g<2>")
        edit("README.md", r"Laravel Rust [0-9]+\.[0-9]+\b(?!\.)", f"Laravel Rust {wanted}")
        edit("e2e/README.md", r"Laravel Rust [0-9]+\.[0-9]+\.[0-9]+", f"Laravel Rust {newest}")
        vendor()
        for folder in existing("rust", "e2e/rust-app", "e2e/app/Modules/.runtime/rust"):
            if Path(folder, "Cargo.lock").is_file():
                run("cargo", "update", "--package", "laravel-rust", cwd=folder)


class LaravelGo:
    key, name = "laravel-go", "Laravel Go"

    def current(self):
        return re.search(r"go\.laravel\.com (v[0-9.]+)", Path("go/go.mod").read_text())[1]

    def newest(self):
        return get("https://proxy.golang.org/go.laravel.com/@latest")["Version"]

    def behind(self, current, newest):
        return current != newest

    def apply(self, newest):
        mods = existing(
            "go/go.mod",
            "e2e/go-app/go.mod",
            "e2e/app/Modules/.runtime/go/go.mod",
            "e2e/app/Modules/Blog/go.mod",
            "e2e/app/Modules/Comments/go.mod",
        )
        for path in mods + ["e2e/run.sh"]:
            edit(path, r"(go\.laravel\.com )v[0-9.]+", rf"\g<1>{newest}")
        for path in ["config/config.php", "docs/src/content/docs/reference/configuration.md"]:
            edit(path, r"('laravel-go' => ')[^']+(')", rf"\g<1>{newest}\g<2>")
        edit("src/Support/Versions.php", r"(DEFAULTS = \[[^\]]*'laravel-go' => ')[^']+(')", rf"\g<1>{newest}\g<2>")
        short = newest.lstrip("v")
        edit("README.md", r"Laravel Go [0-9]+\.[0-9]+\b(?!\.)", f"Laravel Go {caret(short)}")
        edit("e2e/README.md", r"Laravel Go [0-9]+\.[0-9]+\.[0-9]+", f"Laravel Go {short}")
        vendor()
        for mod in mods:
            if Path(mod).with_name("go.sum").is_file():
                run("go", "mod", "tidy", cwd=str(Path(mod).parent))


class Laravel:
    """A new major of Laravel. The constraints take it as well as the current one."""

    key, name = "laravel", "Laravel"
    composers = ["composer.json", "e2e/app/composer.json", "e2e/app/Modules/.runtime/php/composer.json", "e2e/phpcompanion/composer.json"]

    def current(self):
        constraint = json.loads(Path("composer.json").read_text())
        constraint = {**constraint.get("require", {}), **constraint.get("require-dev", {})}["laravel/framework"]
        return str(max(int(major) for major in re.findall(r"\^([0-9]+)", constraint)))

    def newest(self):
        versions = get("https://repo.packagist.org/p2/laravel/framework.json")["packages"]["laravel/framework"]
        return next(v["version"].lstrip("v") for v in versions if re.fullmatch(r"v?[0-9]+\.[0-9]+\.[0-9]+", v["version"]))

    def behind(self, current, newest):
        return int(newest.split(".")[0]) > int(current)

    def apply(self, newest):
        major = int(newest.split(".")[0])
        for path in self.composers:
            # Orchestra Testbench's major is Laravel's minus two.
            for package, wanted in [("laravel/framework", major), ("orchestra/testbench", major - 2)]:
                edit(path, rf'("{re.escape(package)}": ")([^"]+)(")', rf"\g<1>\g<2> || ^{wanted}.0\g<3>")
        run("composer", "update", "--no-interaction", "--no-progress", "--with-all-dependencies")


class Php:
    """A new PHP minor: CI tests it too, and PHPStan analyses up to it."""

    key, name = "php", "PHP"
    workflow = ".github/workflows/tests.yml"

    def current(self):
        versions = re.search(r"^\s+php: \[([^\]]+)\]", Path(self.workflow).read_text(), re.M)[1]
        return max((v.strip(" '\"") for v in versions.split(",")), key=lambda v: tuple(map(int, v.split("."))))

    def newest(self):
        return ".".join(get("https://www.php.net/releases/?json")["8"]["version"].split(".")[:2])

    def behind(self, current, newest):
        return tuple(map(int, newest.split("."))) > tuple(map(int, current.split(".")))

    def apply(self, newest):
        current = self.current()
        edit(self.workflow, r"^(\s+php: \[[^\]]+)\]", rf"\g<1>, '{newest}']")
        minor = newest.split(".")[1]
        edit("phpstan.neon.dist", r"max: 80[0-9]99", f"max: 80{minor}99")
        edit("phpstan.neon.dist", rf"8\.3 to {re.escape(current)}", f"8.3 to {newest}")


def open_request(framework, current, newest):
    branch = f"updates/{framework.key}"
    title = f"Upgrade to {framework.name} {newest}"
    prs = json.loads(output("gh", "pr", "list", "--head", branch, "--state", "open", "--json", "number,title,commits"))
    if prs:
        pr = prs[0]
        if pr["title"] == title:
            print(f"#{pr['number']} is open already: {title}")
            return
        if any(commit["authors"][0]["email"] != BOT[1] for commit in pr["commits"]):
            # Someone worked on the branch: don't push over it.
            run("gh", "pr", "comment", str(pr["number"]), "--body", f"{framework.name} {newest} is out now.")
            return

    run("git", "switch", "--force-create", branch, BASE)
    framework.apply(newest)
    if Path("scripts/generator-data.php").is_file():
        # module:make in a Rust or Go main app reads the default versions from copies of resources/generator.json.
        if not Path("vendor").is_dir():
            run("composer", "install", "--no-interaction", "--no-progress")
        run("php", "scripts/generator-data.php")
        run("scripts/sync-stubs.sh")
    if not output("git", "status", "--porcelain"):
        print(f"{framework.name} {newest} changes nothing here")
        return
    run("git", "add", "--all", ":!e2e/app/vendor")
    run("git", "-c", f"user.name={BOT[0]}", "-c", f"user.email={BOT[1]}", "commit", "--quiet", "-m",
        f"chore(deps): upgrade to {framework.name} {newest}")
    run("git", "push", "--force", "origin", branch)
    body = (
        f"{framework.name} {newest} is out. This package uses {current}.\n\n"
        "The framework updater changed every place that names the version and refreshed the lock files. "
        "If the checks fail, the new release needs changes in the code: push them to this branch, and the "
        "updater leaves it alone. Add a CHANGELOG line before merging.\n"
    )
    if prs:
        run("gh", "pr", "edit", str(prs[0]["number"]), "--title", title, "--body", body)
    else:
        run("gh", "pr", "create", "--head", branch, "--title", title, "--body", body)
    if os.environ.get("START_TESTS"):
        # GitHub's own token doesn't start workflows for the pull request, so start the tests here.
        run("gh", "workflow", "run", "tests.yml", "--ref", branch)
    run("git", "switch", "--quiet", "--detach", BASE)


def main():
    check = "--check" in sys.argv
    only = os.environ.get("ONLY", "")
    failed = False
    for framework in [LaravelRust(), LaravelGo(), Laravel(), Php()]:
        if only and framework.key != only:
            continue
        if framework.key == "php" and os.environ.get("START_TESTS") and not check:
            print("PHP: skipped, since GitHub's own token can't change the workflows. Set FRAMEWORK_UPDATES_TOKEN.")
            continue
        try:
            current, newest = framework.current(), framework.newest()
        except (OSError, KeyError, TypeError, ValueError) as error:
            print(f"{framework.name}: couldn't compare: {error}")
            failed = True
            continue
        if not framework.behind(current, newest):
            print(f"{framework.name}: {current} takes {newest}")
            continue
        print(f"{framework.name}: {newest} is out, this package uses {current}")
        if not check:
            try:
                open_request(framework, current, newest)
            except subprocess.CalledProcessError as error:
                print(f"{framework.name}: {error}")
                failed = True
                run("git", "switch", "--quiet", "--force", "--detach", BASE)
                run("git", "clean", "--quiet", "-d", "--force", "--exclude", "e2e/app/vendor")
    sys.exit(1 if failed else 0)


main()
