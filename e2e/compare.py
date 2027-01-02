#!/usr/bin/env python3
"""Compares folders that PHP's module:make and a Rust or Go main app's wrote: compare.py <expected> <actual>...

Each argument after the first is compared with the first. Only these may differ: the time in a migration's name, and
the command that comments name (`cargo run --` and `go run .` are read as `php artisan`). A link must point where the
expected one does. Prints each difference, with a diff of the file, and exits with 1 if there is any.
"""
import difflib, os, re, sys

TIME = re.compile(rb"\d{4}_\d\d_\d\d_\d{6}")


def normal(data):
    return TIME.sub(b"<time>", data).replace(b"cargo run --", b"php artisan").replace(b"go run .", b"php artisan")


def tree(root):
    """Every file and link under root, by its path with the time in it read as <time>."""
    found = {}
    for folder, folders, files in os.walk(root):
        for name in folders + files:
            path = os.path.join(folder, name)
            key = TIME.sub(b"<time>", os.path.relpath(path, root).encode()).decode()
            if os.path.islink(path):
                found[key] = ("link", os.readlink(path))
            elif os.path.isfile(path):
                with open(path, "rb") as file:
                    found[key] = ("file", normal(file.read()))
        # A linked folder, such as a companion's public, is compared as a link.
        folders[:] = [name for name in folders if not os.path.islink(os.path.join(folder, name))]
    return found


def main():
    expected_root, *others = sys.argv[1:]
    expected = tree(expected_root)
    if not expected:
        print(f"FAIL  {expected_root} is empty")
        return 1
    failed = False
    for root in others:
        actual = tree(root)
        differences = []
        for key in sorted(set(expected) | set(actual)):
            if key not in actual:
                differences.append(f"missing {key}")
            elif key not in expected:
                differences.append(f"extra {key}")
            elif expected[key] != actual[key]:
                want, got = expected[key], actual[key]
                if want[0] == "file" and got[0] == "file":
                    diff = difflib.unified_diff(
                        want[1].decode("utf-8", "replace").splitlines(),
                        got[1].decode("utf-8", "replace").splitlines(),
                        f"{expected_root}/{key}", f"{root}/{key}", lineterm="",
                    )
                    differences.append(f"differs {key}\n" + "\n".join(diff))
                else:
                    differences.append(f"differs {key}: {want[0]} {want[1]!r:.80} and {got[0]} {got[1]!r:.80}")
        if differences:
            failed = True
            print(f"FAIL  {root} differs from {expected_root}:")
            for difference in differences:
                print("      " + difference.replace("\n", "\n      "))
        else:
            print(f"ok    {root} is the same as {expected_root} ({len(expected)} files)")
    return 1 if failed else 0


sys.exit(main())
