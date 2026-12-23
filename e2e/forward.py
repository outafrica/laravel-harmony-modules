#!/usr/bin/env python3
"""Checks that the app's modules in Rust and Go answer at the app's own address. run.sh runs it in the app's folder.

The first part uses the real companions. In the second, a small server stands in for them, to see exactly what the app
passes on.
"""
import gzip, http.cookiejar, http.server, os, pathlib, re, signal, socket, subprocess, sys, threading, time, urllib.error, urllib.request

MAIN, RUST, GO = (int(os.environ[name]) for name in ("MAIN_PORT", "MODULES_RUST_PORT", "MODULES_GO_PORT"))
ROOT = f"http://127.0.0.1:{MAIN}"
failed = []


def check(name, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + name + (f"  [{detail}]" if not ok else ""), flush=True)
    if not ok:
        failed.append(name)


def listens(port, host="127.0.0.1"):
    try:
        socket.create_connection((host, port), 1).close()
        return True
    except OSError:
        return False


def wait(condition, seconds=300):
    until = time.time() + seconds
    while not condition() and time.time() < until:
        time.sleep(0.2)
    return condition()


def get(url, browser=None, data=None, headers={}, method=None):
    request = urllib.request.Request(url if url.startswith("http") else ROOT + url, data, headers, method=method)
    try:
        answer = (browser or urllib.request.build_opener()).open(request, timeout=30)
    except urllib.error.HTTPError as error:
        answer = error
    return answer.status, answer.read().decode("utf-8", "replace")


def artisan(*arguments):
    return subprocess.run(["php", "artisan", *arguments], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)


def serve_modules():
    return subprocess.Popen(["php", "artisan", "module:serve"], stdout=open("serve.log", "a"), stderr=subprocess.STDOUT)


router = pathlib.Path("vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php").resolve()
app = subprocess.Popen(["php", "-d", "max_execution_time=60", "-d", "upload_max_filesize=12M", "-d", "post_max_size=16M", "-S", f"127.0.0.1:{MAIN}", router], cwd="public", env={**os.environ, "PHP_CLI_SERVER_WORKERS": "4"},
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
modules = None
try:
    wait(lambda: listens(MAIN), 20)
    print("== real companions")
    status, body = get("/payments")
    check("before module:serve runs, a module's page is a 503 that names it", status == 503 and "module:serve" in body, f"{status} {body[:200]}")

    modules = serve_modules()
    if not wait(lambda: (listens(RUST) and listens(GO)) or modules.poll() is not None) or modules.poll() is not None:
        sys.exit("module:serve did not start:\n" + open("serve.log").read()[-3000:])
    for name, path, port in (("Payments", "/payments", RUST), ("Blog", "/blog", GO)):
        check(f"{name}: its page is at the app's own address", get(path) == (200, f"{name} works."), str(get(path)))
        check(f"{name}: an address it doesn't have is a 404", get(path + "/nothing")[0] == 404)
        check(f"{name}: its companion refuses a request without the secret", get(f"http://127.0.0.1:{port}{path}")[0] == 421)
        check(f"{name}: its companion refuses a wrong secret", get(f"http://127.0.0.1:{port}{path}", headers={"X-Module-Secret": "0" * 64})[0] == 421)

        edge, content = "----edge", bytes(range(256)) * 12000
        upload = (f'--{edge}\r\nContent-Disposition: form-data; name="title"\r\n\r\n  spaces  \r\n--{edge}\r\nContent-Disposition: form-data; name="file"; filename="my photo.png"\r\n'
                  f"Content-Type: image/png\r\n\r\n").encode() + content + f"\r\n--{edge}--\r\n".encode()
        answer = get(f"/api{path}/upload", data=upload, headers={"Content-Type": f"multipart/form-data; boundary={edge}"})
        check(f"{name}: an upload of 3 MB reaches its API whole", answer == (200, f"spaces|my photo.png|{len(content)}|{sum(content)}"), str(answer)[:300])

        status, tags = get(f"/api{path}/assets")
        script = re.search(r'src="[^"]*?(/build/assets/[a-z]+-[0-9a-z]+\.js)"', tags)
        check(f"{name}: its page finds its script in the app's Vite build", status == 200 and script is not None and name.lower() in script.group(1), f"{status} {tags[:300]}")
        if script:
            check(f"{name}: the web server serves that script, with no companion", get(script.group(1)) == (200, f'console.log("{name.lower()}");\n'), str(get(script.group(1)))[:200])

    addresses = [a for a in re.findall(r"inet (\d+\.\d+\.\d+\.\d+)", subprocess.run(["ifconfig"], capture_output=True, text=True).stdout) if not a.startswith("127.")]
    check("the companions only listen on this machine", not any(listens(port, a) for a in addresses for port in (RUST, GO)), str(addresses))

    jar = http.cookiejar.CookieJar()
    browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    get("/", browser)
    for path in ("/payments", "/blog", "/payments", "/blog"):
        get(path, browser)
    cookies = {(c.name, c.path) for c in jar}
    own = {n for n, _ in cookies if n.endswith("session")}
    check("PHP, Rust and Go keep sessions of their own", len(own) == 3, str(cookies))
    token = urllib.request.unquote(next((c.value for c in jar if c.name == "XSRF-TOKEN" and c.path == "/"), ""))
    answer = get("/form", browser, b"x=1", {"X-XSRF-TOKEN": token})
    check("a form on a PHP page still works after visiting Rust and Go pages", answer == (200, "form accepted"), str(answer)[:200])
    check("that form needs its token", get("/form", browser, b"x=1")[0] == 419)

    artisan("module:disable", "Payments")
    check("a disabled module's address is a 404", get("/payments")[0] == 404)
    artisan("module:enable", "Payments")
    cached = artisan("route:cache")
    check("modules answer with cached routes", cached.returncode == 0 and get("/payments")[0] == 200, cached.stdout)
    artisan("module:disable", "Payments")
    check("a disabled module's address is a 404 with cached routes", get("/payments")[0] == 404)
    artisan("module:enable", "Payments"), artisan("route:clear")

    modules.send_signal(signal.SIGTERM)
    check("module:serve stops when asked", wait(lambda: modules.poll() is not None, 40) and modules.returncode == 0, str(modules.returncode))
    check("and leaves no companion behind", not listens(RUST) and not listens(GO))

    print("== exactly what the app passes on")
    ZIPPED, received = gzip.compress(b"hello"), []

    class Module(http.server.BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def answer(self):
            body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
            received.append((self.command, self.path, [(k.lower(), v) for k, v in self.headers.items()], body))
            if "stream" in self.path:
                self.send_response(200); self.send_header("Transfer-Encoding", "chunked"); self.send_header("Content-Type", "text/event-stream"); self.end_headers()
                for part in (b"first", b"second"):
                    self.wfile.write(b"%x\r\n%s\r\n" % (len(part), part)); self.wfile.flush(); time.sleep(1.5)
                self.wfile.write(b"0\r\n\r\n")
                return
            if "hang" in self.path:
                time.sleep(6)
            self.send_response(302)
            for name, value in [("Location", "http://elsewhere.test/a"), ("Set-Cookie", "a=1; Path=/"), ("Set-Cookie", "b=2; Path=/"), ("Content-Encoding", "gzip"), ("X-Own", "kept"), ("Content-Length", str(len(ZIPPED)))]:
                self.send_header(name, value)
            self.end_headers(); self.wfile.write(ZIPPED)

        do_GET = do_POST = do_PUT = do_DELETE = do_PATCH = answer

        def log_message(self, *_):
            pass

        def handle_error(self, *_):
            pass

    def send(*lines, body=b"", until=None):
        received.clear()
        with socket.create_connection(("127.0.0.1", MAIN), 10) as s:
            s.sendall("\r\n".join([*lines, "", ""]).encode("latin-1") + body)
            answer = b""
            try:
                while part := s.recv(65536):
                    answer += part
                    if until and until in answer:
                        break
            except (TimeoutError, ConnectionResetError):
                pass
        return answer

    for port in (RUST, GO):
        threading.Thread(target=http.server.ThreadingHTTPServer(("127.0.0.1", port), Module).serve_forever, daemon=True).start()
    host, close = f"Host: 127.0.0.1:{MAIN}", "Connection: close"
    own = {"x-forwarded-for": "127.0.0.1", "x-forwarded-host": f"127.0.0.1:{MAIN}", "x-forwarded-proto": "http", "x-forwarded-port": str(MAIN), "host": f"127.0.0.1:{MAIN}"}
    for path in ("/payments", "/blog"):
        for trick in ("close", "close, X-Forwarded-For, X-Forwarded-Host, X-Module-Secret, Host"):
            send(f"GET {path} HTTP/1.1", host, f"Connection: {trick}", "X-Forwarded-For: 6.6.6.6", "X-Forwarded-Host: evil.test", "X-Forwarded-Proto: https", "X-Forwarded-Port: 1", "X-Forwarded-Prefix: /evil",
                 "Forwarded: for=6.6.6.6;host=evil.test", "X-Module-Secret: guess", "X_Module_Secret: guess", "X-Module-User: 1", "X_Forwarded_For: 6.6.6.6", "Cookie: s=a%2Bb+c=; other=1")
            headers = received[0][2] if received else []
            got = {name: [v for k, v in headers if k == name] for name in own}
            check(f"{path}: the app itself says who the visitor is ({trick[:14]})", got == {k: [v] for k, v in own.items()}, str(got))
            secrets = [v for k, v in headers if "secret" in k]
            check(f"{path}: only the app's secret arrives ({trick[:14]})", len(secrets) == 1 and re.fullmatch("[0-9a-f]{64}", secrets[0]) is not None, str(len(secrets)))
            check(f"{path}: none of the visitor's copies arrive ({trick[:14]})", headers and not [h for h in headers if re.search("evil|6.6.6.6|guess", h[1]) or h[0] in ("forwarded", "x-module-user")], str(headers))
            check(f"{path}: cookies arrive as they were sent ({trick[:14]})", [v for k, v in headers if k == "cookie"] == ["s=a%2Bb+c=; other=1"])

        url = f"{path}/a%2Fb%20c?x=1;y=1&z&q=%26"
        head, _, body = send(f"GET {url} HTTP/1.1", host, close).partition(b"\r\n\r\n")
        lines = head.decode("latin-1").lower().split("\r\n")
        check(f"{path}: the address arrives as it was sent", [r[1] for r in received] == [url], str([r[1] for r in received]))
        check(f"{path}: a redirect goes to the visitor", " 302" in lines[0] and "location: http://elsewhere.test/a" in lines, str(lines))
        check(f"{path}: the module's cookies and headers arrive, and no session of the app", [l for l in lines if l.startswith("set-cookie")] == ["set-cookie: a=1; path=/", "set-cookie: b=2; path=/"] and "x-own: kept" in lines, str(lines))
        check(f"{path}: a compressed page stays compressed", body == ZIPPED and "content-encoding: gzip" in lines, str(body))

        for name, kind, sent in (("a body", "application/octet-stream", bytes(range(256)) * 4000), ("a form", "application/x-www-form-urlencoded", b"_method=DELETE&name=++spaces++&empty=")):
            send(f"POST {path}/x HTTP/1.1", host, close, f"Content-Type: {kind}", f"Content-Length: {len(sent)}", body=sent)
            check(f"{path}: {name} arrives byte for byte", [(r[0], r[3] == sent) for r in received] == [("POST", True)], str([(r[0], len(r[3])) for r in received]))

        for method in ("POST", "PUT", "PATCH"):
            send(f"{method} {path}/x HTTP/1.1", host, close, f"Content-Type: multipart/form-data; boundary={edge}", f"Content-Length: {len(upload)}", body=upload)
            check(f"{path}: an upload sent with {method} arrives whole", [(r[0], b"  spaces  " in r[3], content in r[3]) for r in received] == [(method, True, True)], str([(r[0], len(r[3])) for r in received]))

        send(f"POST {path}/x HTTP/1.1", host, "Content-Length: 5", "Transfer-Encoding: chunked", close, body=f"0\r\n\r\nGET {path}/hidden HTTP/1.1\r\nHost: x\r\n\r\n".encode())
        check(f"{path}: a request hidden inside another is not passed on", not any("hidden" in r[1] for r in received), str([r[:2] for r in received]))
        for trick in (f"{path}/../blog", f"{path}/%2e%2e/blog", f"{path[1:]}/@127.0.0.1:{GO}/", f"@127.0.0.1:{GO}{path}", f"http://127.0.0.1:{GO}{path}/x"):
            send(f"GET {trick} HTTP/1.1", host, close)
            check(f"{path}: the address {trick} reaches no other place", all(r[1].startswith(path + "/") and ".." not in urllib.request.unquote(r[1]) for r in received), str([r[1] for r in received]))

        start = time.time()
        send(f"GET {path}/stream HTTP/1.1", host, close, until=b"first")
        check(f"{path}: a page sent in parts arrives in parts", time.time() - start < 1.4, f"{time.time() - start:.1f}s")
    start = time.time()
    status, _ = get("/payments/hang")
    check("a module that hangs gives a 503 after the timeout", status == 503 and time.time() - start < 5, f"{status} {time.time() - start:.1f}s")
finally:
    os.killpg(app.pid, signal.SIGTERM)
    app.wait()
    if modules and modules.poll() is None:
        modules.send_signal(signal.SIGTERM)
        modules.wait()

print(f"{len(failed)} failed" if failed else "all passed")
sys.exit(bool(failed))
