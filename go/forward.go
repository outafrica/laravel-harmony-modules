package modules

import (
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"regexp"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/web"
)

// Forward sends a request for a module in another language to the companion
// that runs it, and its answer back. modules.New puts it right after
// TrustHosts, before the session starts: the companion reads the cookies
// itself, so this app never opens the session that the companion is using.
type Forward struct {
	// routes maps each address prefix to its module.
	routes     map[string]route
	store      string
	debug      bool
	shared     bool
	secret     string
	transports map[string]*http.Transport
}

type route struct {
	module    string
	prefix    string
	companion *companion
}

// newForward returns the middleware for the modules in other languages.
func newForward(list []found, companions map[string]*companion, store, secret string, debug, shared bool) *Forward {
	f := &Forward{routes: map[string]route{}, store: store, debug: debug, shared: shared, secret: secret, transports: map[string]*http.Transport{}}
	for _, module := range list {
		c, ok := companions[module.Language]
		// A module compiled into this app has no companion; it only answers
		// 404 while disabled. One in a language without a companion is left alone.
		if !ok && module.Language != "go" {
			continue
		}
		for _, prefix := range append([]string{module.Prefix, "api/" + module.Prefix}, module.Also...) {
			f.routes[prefix] = route{module: module.Name, prefix: module.Prefix, companion: c}
		}
		if c == nil {
			continue
		}
		if _, ok := f.transports[c.language]; !ok {
			// The zero Proxy ignores HTTP_PROXY: the secret must not leave this machine.
			// A companion that sends nothing for its timeout has given up.
			f.transports[c.language] = &http.Transport{DisableCompression: true, MaxIdleConnsPerHost: 100, ResponseHeaderTimeout: c.timeout}
		}
	}

	return f
}

// dots finds a "." or ".." segment, which some servers resolve, so that the
// address could reach another module than the one it names.
var dots = regexp.MustCompile(`(^|[/\\])\.\.?([/\\]|$)`)

func (f *Forward) Handle(r *web.Request, next web.Next) *web.Response {
	route, ok := f.find(r.URL.Path)
	if !ok {
		return next(r)
	}
	if path, err := url.PathUnescape(r.URL.EscapedPath()); err != nil || dots.MatchString(path) {
		return web.Abort(http.StatusNotFound)
	}
	var conn *db.DB
	if strings.HasPrefix(f.store, "table:") {
		conn = db.From(r)
	}
	// A module compiled into this app has no companion.
	if on, err := enabled(r, conn, f.store, route.module, route.companion == nil); err != nil {
		return web.Fail(err)
	} else if !on {
		return web.Abort(http.StatusNotFound)
	}
	c := route.companion
	if c == nil {
		return next(r)
	}

	var w http.ResponseWriter
	proxy := &httputil.ReverseProxy{
		Transport:     f.transports[c.language],
		FlushInterval: -1,
		// ReverseProxy has already removed the headers that describe one
		// connection, and the client's own Forwarded and X-Forwarded-*.
		Rewrite: func(proxy *httputil.ProxyRequest) {
			proxy.SetURL(&url.URL{Scheme: "http", Host: fmt.Sprintf("127.0.0.1:%d", c.port)})
			// ReverseProxy drops the parts of a query that Go can't read.
			proxy.Out.URL.RawQuery = proxy.In.URL.RawQuery
			for name := range proxy.Out.Header {
				if strings.HasPrefix(name, "X-Forwarded-") || strings.HasPrefix(name, "X-Module-") {
					proxy.Out.Header.Del(name)
				}
			}
			scheme, port := "http", "80"
			if r.IsSecure() {
				scheme, port = "https", "443"
			}
			if _, own, err := net.SplitHostPort(r.Host); err == nil {
				port = own
			}
			proxy.Out.Host = r.Host
			proxy.Out.Header.Set("X-Forwarded-For", r.IP())
			proxy.Out.Header.Set("X-Forwarded-Host", r.Host)
			proxy.Out.Header.Set("X-Forwarded-Proto", scheme)
			proxy.Out.Header.Set("X-Forwarded-Port", port)
			proxy.Out.Header.Set("X-Module-Secret", f.secret)
			proxy.Out.Header.Set(web.RequestIDHeader, r.ID())
		},
		ModifyResponse: func(res *http.Response) error {
			if res.StatusCode == http.StatusMisdirectedRequest {
				return fmt.Errorf("port %d belongs to another app, or to a companion that started with another APP_KEY; start module:serve again, or set MODULES_%s_PORT",
					c.port, strings.ToUpper(c.language))
			}
			// This app sends the same request ID itself.
			res.Header.Del(web.RequestIDHeader)
			// The companion's headers replace those that this app's middleware set before it, such as
			// SecurityHeaders: the proxy adds them to this app's own.
			for name := range res.Header {
				w.Header().Del(name)
			}
			if !f.shared {
				underPrefix(res, "/"+route.prefix)
			}

			return nil
		},
		ErrorHandler: func(w http.ResponseWriter, _ *http.Request, err error) {
			reason := fmt.Sprintf("The %s companion does not answer on port %d. Is module:serve running? %v", c.language, c.port, err)
			if strings.Contains(err.Error(), "belongs to another app") {
				reason = err.Error()
			}
			slog.Warn("forwarding to a module failed", "module", route.module, "error", reason)
			if f.debug {
				http.Error(w, reason, http.StatusServiceUnavailable)

				return
			}
			http.Error(w, http.StatusText(http.StatusServiceUnavailable), http.StatusServiceUnavailable)
		},
	}

	return web.WrapHandler(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		w = writer
		proxy.ServeHTTP(writer, request)
	}))(r)
}

// find returns the module that owns the address: the one with the longest
// address that the path starts with, segment by segment, so that a module can
// own auth/login while another owns auth.
func (f *Forward) find(path string) (route, bool) {
	path = strings.Trim(path, "/")
	for {
		if found, ok := f.routes[path]; ok {
			return found, true
		}
		i := strings.LastIndex(path, "/")
		if i < 0 {
			return route{}, false
		}
		path = path[:i]
	}
}

// underPrefix moves the module's XSRF-TOKEN cookie below its address. PHP,
// Rust and Go all call this cookie the same, and JavaScript sends it back with
// forms. Below the module's own address, the browser prefers this one.
func underPrefix(res *http.Response, prefix string) {
	cookies := res.Header.Values("Set-Cookie")
	if len(cookies) == 0 {
		return
	}
	res.Header.Del("Set-Cookie")
	for _, line := range cookies {
		if cookie, err := http.ParseSetCookie(line); err == nil && cookie.Name == "XSRF-TOKEN" && (cookie.Path == "/" || cookie.Path == "") {
			cookie.Path = prefix
			line = cookie.String()
		}
		res.Header.Add("Set-Cookie", line)
	}
}

// Compile-time check that Forward is a middleware.
var _ web.Middleware = (*Forward)(nil)
