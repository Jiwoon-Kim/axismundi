use std::net::{IpAddr, Ipv4Addr};

use ureq::unversioned::{
    resolver::{DefaultResolver, ResolvedSocketAddrs, Resolver},
    transport::{DefaultConnector, NextTimeout},
};

use crate::{
    Error,
    http::{checked_http_url, platform_tls},
};

const LIMIT: u64 = 2 * 1024 * 1024;
/// A full-size image a reader opened on purpose (a media viewer): larger than an inline one, still bounded.
pub const FULL_LIMIT: u64 = 16 * 1024 * 1024;

/// Public image bytes only. No authentication, cookies, or persistent cache.
///
/// The URL comes from a remote document and loads without the reader asking, so every hop may
/// connect only to a public address, checked on the address actually dialled (not the name, which
/// could resolve differently between a check and the connect). `trusted_origins` is the server of the
/// connection showing the image, which may sit on a private network; nothing else is exempt.
pub fn read_public_image(url: &str, follow_redirects: bool, trusted_origins: &[String]) -> Result<Vec<u8>, Error> {
    let address = checked_http_url(url)?;
    if address.scheme() != "https" {
        return Err(Error::Shape("Image URL must use HTTPS".into()));
    }
    fetch_image(&address, if follow_redirects { 3 } else { 0 }, trusted_origins)
}

/// As `read_public_image`, for a full-size image the reader opened: up to `FULL_LIMIT` instead of the inline limit.
/// The same checks apply to every hop.
pub fn read_full_public_image(url: &str, follow_redirects: bool, trusted_origins: &[String]) -> Result<Vec<u8>, Error> {
    let address = checked_http_url(url)?;
    if address.scheme() != "https" {
        return Err(Error::Shape("Image URL must use HTTPS".into()));
    }
    fetch_image_up_to(&address, if follow_redirects { 3 } else { 0 }, trusted_origins, FULL_LIMIT)
}

/// Resolves as usual, then keeps only public addresses unless the origin is trusted.
#[derive(Debug)]
struct PublicAddresses {
    trusted_origins: Vec<String>,
}

impl Resolver for PublicAddresses {
    fn resolve(&self, uri: &ureq::http::Uri, config: &ureq::config::Config, timeout: NextTimeout) -> Result<ResolvedSocketAddrs, ureq::Error> {
        let resolved = DefaultResolver::default().resolve(uri, config, timeout)?;
        let origin = url::Url::parse(&uri.to_string()).map(|url| url.origin().ascii_serialization()).unwrap_or_default();
        if self.trusted_origins.iter().any(|trusted| *trusted == origin) {
            return Ok(resolved);
        }
        let mut public = self.empty();
        for address in resolved.iter().filter(|address| is_public(address.ip())) {
            public.push(*address);
        }
        if public.is_empty() {
            return Err(ureq::Error::Io(std::io::Error::new(
                std::io::ErrorKind::PermissionDenied,
                "image host is not a public address",
            )));
        }
        Ok(public)
    }
}

/// Globally routable unicast. Loopback, private, link-local, shared, documentation, benchmarking,
/// multicast and reserved ranges are not, nor IPv6 forms that embed such an IPv4 address.
fn is_public(address: IpAddr) -> bool {
    match address {
        IpAddr::V4(v4) => is_public_v4(v4),
        IpAddr::V6(v6) => {
            if let Some(v4) = v6.to_ipv4_mapped() {
                return is_public_v4(v4);
            }
            let s = v6.segments();
            if s[0] == 0x64 && s[1] == 0xff9b && s[2..6] == [0, 0, 0, 0] {
                // NAT64 well-known prefix: the last 32 bits are the IPv4 destination.
                return is_public_v4(Ipv4Addr::new((s[6] >> 8) as u8, s[6] as u8, (s[7] >> 8) as u8, s[7] as u8));
            }
            !(v6.is_unspecified()
                || v6.is_loopback()
                || v6.is_multicast()
                || s[0..6] == [0, 0, 0, 0, 0, 0] // IPv4-compatible (deprecated)
                || (s[0] & 0xfe00) == 0xfc00 // unique local
                || (s[0] & 0xffc0) == 0xfe80 // link-local
                || (s[0] & 0xffc0) == 0xfec0 // site-local (deprecated)
                || (s[0] == 0x64 && s[1] == 0xff9b) // local-use NAT64
                || (s[0] == 0x2001 && s[1] == 0x0db8)) // documentation
        }
    }
}

fn is_public_v4(v4: Ipv4Addr) -> bool {
    let [a, b, c, _] = v4.octets();
    !(v4.is_unspecified()
        || v4.is_loopback()
        || v4.is_private()
        || v4.is_link_local()
        || v4.is_broadcast()
        || v4.is_documentation()
        || v4.is_multicast()
        || a == 0
        || (a == 100 && (b & 0xc0) == 64) // shared address space
        || (a == 192 && b == 0 && c == 0) // IETF protocol assignments
        || (a == 198 && (b & 0xfe) == 18) // benchmarking
        || a >= 240) // reserved
}

fn image_agent(trusted_origins: &[String]) -> ureq::Agent {
    let config = ureq::Agent::config_builder()
        .http_status_as_error(false)
        .max_redirects(0)
        .tls_config(platform_tls())
        .timeout_global(Some(std::time::Duration::from_secs(30)))
        .user_agent("axismundi-jmap-client/0.1")
        // No environment proxy: a CONNECT proxy resolves the target itself, and the address check
        // above would then only see the proxy's address.
        .proxy(None)
        .build();
    ureq::Agent::with_parts(config, DefaultConnector::default(), PublicAddresses { trusted_origins: trusted_origins.to_vec() })
}

fn fetch_image(address: &url::Url, max_hops: u8, trusted_origins: &[String]) -> Result<Vec<u8>, Error> {
    fetch_image_up_to(address, max_hops, trusted_origins, LIMIT)
}

fn fetch_image_up_to(address: &url::Url, max_hops: u8, trusted_origins: &[String], limit: u64) -> Result<Vec<u8>, Error> {
    let agent = image_agent(trusted_origins);
    let mut current = address.clone();
    let mut hops = 0;
    let mut response = loop {
        let response = agent
            .get(current.as_str())
            .header(
                "Accept",
                "image/png, image/apng, image/jpeg, image/gif, image/webp, image/avif, image/bmp",
            )
            .call()
            .map_err(|error| Error::Transport(error.to_string()))?;
        if !matches!(response.status().as_u16(), 301 | 302 | 303 | 307 | 308) {
            break response;
        }
        if hops == max_hops {
            return Err(Error::Shape("Too many image redirects".into()));
        }
        let location = response
            .headers()
            .get("Location")
            .and_then(|value| value.to_str().ok())
            .ok_or_else(|| Error::Shape("Missing image redirect location".into()))?;
        let next = current
            .join(location)
            .map_err(|_| Error::Shape("Invalid image redirect location".into()))?;
        current = checked_http_url(next.as_str())?;
        if current.scheme() != address.scheme() {
            return Err(Error::Shape("Image redirect must use HTTPS".into()));
        }
        hops += 1;
    };
    if !response.status().is_success() {
        return Err(Error::Status {
            status: response.status().as_u16(),
            body: String::new(),
        });
    }
    let declared = response
        .headers()
        .get("Content-Type")
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.split(';').next())
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();
    if !RASTER.contains(&declared.as_str()) && !unlabelled(&declared) {
        return Err(Error::Shape("Unsupported raster image type".into()));
    }
    let bytes = response
        .body_mut()
        .with_config()
        .limit(limit)
        .read_to_vec()
        .map_err(|_| Error::Shape("Image is too large or could not be read".into()))?;
    if raster_type(&declared, &bytes).is_none() {
        return Err(Error::Shape(
            "Image bytes do not match their declared type".into(),
        ));
    }
    Ok(bytes)
}

/// The raster types read. Never SVG: it is a document that can carry script and outside requests.
const RASTER: [&str; 7] = ["image/png", "image/apng", "image/jpeg", "image/gif", "image/webp", "image/avif", "image/bmp"];

/// A response that does not name its type. misskey.io's media server sends its animated PNG custom
/// emoji (`.apng`) as `application/octet-stream`; browsers show them by their bytes, as `<img>` does.
fn unlabelled(declared: &str) -> bool {
    matches!(declared, "" | "application/octet-stream")
}

/// The raster type of an image: the declared one when the bytes match it, or, for an unlabelled
/// response, the one whose signature the bytes begin with. Anything else is not read.
fn raster_type(declared: &str, bytes: &[u8]) -> Option<&'static str> {
    if unlabelled(declared) {
        return RASTER.into_iter().find(|mime| raster_matches(mime, bytes));
    }
    RASTER.into_iter().find(|mime| *mime == declared).filter(|mime| raster_matches(mime, bytes))
}

fn raster_matches(mime: &str, bytes: &[u8]) -> bool {
    match mime {
        // An animated PNG is a PNG (same signature); some servers send it as image/apng.
        "image/png" | "image/apng" => bytes.starts_with(b"\x89PNG\r\n\x1a\n"),
        "image/jpeg" => bytes.starts_with(b"\xff\xd8\xff"),
        "image/gif" => bytes.starts_with(b"GIF87a") || bytes.starts_with(b"GIF89a"),
        "image/webp" => bytes.starts_with(b"RIFF") && bytes.get(8..12) == Some(b"WEBP"),
        "image/avif" => bytes.get(4..12) == Some(b"ftypavif"),
        "image/bmp" => bytes.starts_with(b"BM"),
        _ => false,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn follows_a_bounded_relative_redirect_chain() {
        use std::io::{BufRead, BufReader, Write};
        use std::net::TcpListener;
        for hops in [3, 4] {
            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let address =
                url::Url::parse(&format!("http://{}/0", listener.local_addr().unwrap())).unwrap();
            let server = std::thread::spawn(move || {
                for step in 0..=hops.min(3) {
                    let (mut stream, _) = listener.accept().unwrap();
                    let mut reader = BufReader::new(&mut stream);
                    loop {
                        let mut line = String::new();
                        assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                        assert!(!line.to_ascii_lowercase().starts_with("authorization:"));
                        assert!(!line.to_ascii_lowercase().starts_with("cookie:"));
                        if line == "\r\n" {
                            break;
                        }
                    }
                    if step == hops {
                        write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: image/gif\r\nContent-Length: 6\r\nConnection: close\r\n\r\nGIF89a").unwrap();
                    } else {
                        write!(stream, "HTTP/1.1 302 Found\r\nLocation: /{}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", step+1).unwrap();
                    }
                }
            });
            let result = fetch_image(&address, 3, &[address.origin().ascii_serialization()]);
            assert_eq!(result.is_ok(), hops == 3);
            server.join().unwrap();
        }
    }

    #[test]
    fn wire_request_has_no_credentials_and_rejects_oversized_response() {
        use std::{
            io::{BufRead, BufReader, Write},
            net::TcpListener,
            time::Duration,
        };
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let url =
            url::Url::parse(&format!("http://{}/image", listener.local_addr().unwrap())).unwrap();
        assert!(read_public_image(url.as_str(), true, &[]).is_err());
        let server = std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            stream
                .set_read_timeout(Some(Duration::from_secs(5)))
                .unwrap();
            let mut reader = BufReader::new(&stream);
            let mut request = String::new();
            loop {
                let mut line = String::new();
                assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                if line == "\r\n" {
                    break;
                }
                request.push_str(&line.to_ascii_lowercase());
            }
            assert!(request.starts_with("get /image "));
            assert!(!request.contains("\nauthorization:") && !request.contains("\ncookie:"));
            drop(reader);
            write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: image/gif\r\nContent-Length: {}\r\nConnection: close\r\n\r\n", LIMIT+1).unwrap();
            let mut bytes = vec![0; (LIMIT + 1) as usize];
            bytes[..6].copy_from_slice(b"GIF89a");
            let _ = stream.write_all(&bytes);
        });
        assert!(fetch_image(&url, 0, &[url.origin().ascii_serialization()]).is_err());
        server.join().unwrap();
    }

    /// An image opened on purpose may pass the inline limit, up to its own.
    #[test]
    fn a_full_image_reads_past_the_inline_limit_up_to_its_own() {
        use std::{
            io::{BufRead, BufReader, Write},
            net::TcpListener,
        };
        for (size, read) in [(LIMIT + 1, true), (FULL_LIMIT + 1, false)] {
            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let url = url::Url::parse(&format!("http://{}/image", listener.local_addr().unwrap())).unwrap();
            let server = std::thread::spawn(move || {
                let (mut stream, _) = listener.accept().unwrap();
                let mut reader = BufReader::new(&stream);
                let mut line = String::new();
                while reader.read_line(&mut line).unwrap() > 0 && line != "\r\n" {
                    line.clear();
                }
                drop(reader);
                write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: image/gif\r\nContent-Length: {size}\r\nConnection: close\r\n\r\n").unwrap();
                let mut bytes = vec![0; size as usize];
                bytes[..6].copy_from_slice(b"GIF89a");
                let _ = stream.write_all(&bytes);
            });
            let result = fetch_image_up_to(&url, 0, &[url.origin().ascii_serialization()], FULL_LIMIT);
            assert_eq!(result.map(|bytes| bytes.len() as u64).ok(), read.then_some(size), "{size} bytes");
            server.join().unwrap();
        }
    }

    #[test]
    fn only_public_addresses_are_dialled() {
        for private in [
            "127.0.0.1", "10.1.2.3", "172.16.0.1", "192.168.1.1", "169.254.169.254", "100.64.0.1",
            "0.0.0.0", "192.0.0.8", "198.18.0.1", "192.0.2.1", "224.0.0.1", "255.255.255.255", "240.0.0.1",
            "::1", "::", "fc00::1", "fd12::1", "fe80::1", "fec0::1", "ff02::1", "2001:db8::1",
            "::ffff:127.0.0.1", "::ffff:10.0.0.1", "64:ff9b::a00:1", "64:ff9b:1::1", "::127.0.0.1",
        ] {
            assert!(!is_public(private.parse().unwrap()), "{private}");
        }
        for public in ["93.184.216.34", "1.1.1.1", "2606:4700::1111", "::ffff:93.184.216.34", "64:ff9b::5db8:d822"] {
            assert!(is_public(public.parse().unwrap()), "{public}");
        }
    }

    /// A remote document naming a loopback host never reaches it, and a trusted origin does not
    /// extend to another host that redirects lead to.
    #[test]
    fn untrusted_private_hosts_are_never_connected() {
        use std::io::{BufRead, BufReader, Write};
        use std::net::TcpListener;
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        listener.set_nonblocking(true).unwrap();
        let port = listener.local_addr().unwrap().port();
        let direct = url::Url::parse(&format!("http://127.0.0.1:{port}/image")).unwrap();
        let error = fetch_image(&direct, 0, &[]).unwrap_err();
        assert!(error.to_string().contains("not a public address"), "{error}");
        assert!(listener.accept().is_err(), "the loader connected to an untrusted loopback host");

        // Trusted 127.0.0.1 redirects to localhost: same machine, different origin, so refused.
        listener.set_nonblocking(false).unwrap();
        let server = std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            let mut reader = BufReader::new(&mut stream);
            loop {
                let mut line = String::new();
                assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                if line == "\r\n" { break; }
            }
            write!(stream, "HTTP/1.1 302 Found\r\nLocation: http://localhost:{port}/next\r\nContent-Length: 0\r\nConnection: close\r\n\r\n").unwrap();
            listener.set_nonblocking(true).unwrap();
            std::thread::sleep(std::time::Duration::from_millis(300));
            assert!(listener.accept().is_err(), "the loader followed a redirect to an untrusted host");
        });
        assert!(fetch_image(&direct, 3, &[direct.origin().ascii_serialization()]).is_err());
        server.join().unwrap();
    }

    /// Only discriminating when a proxy variable is set (ureq reads it at build time): run with
    /// ALL_PROXY=http://127.0.0.1:9 to see it fail without `.proxy(None)`. Setting the variable here
    /// would leak into tests running in parallel.
    #[test]
    fn image_agent_ignores_environment_proxies() {
        assert!(image_agent(&[]).config().proxy().is_none());
    }

    #[test]
    fn rejects_svg_even_when_labelled_as_raster() {
        assert!(!raster_matches(
            "image/png",
            b"<svg xmlns='http://www.w3.org/2000/svg'/>"
        ));
        assert!(!raster_matches("image/svg+xml", b"<svg/>"));
        assert!(raster_matches("image/gif", b"GIF89a"));
        assert!(raster_matches("image/apng", b"\x89PNG\r\n\x1a\n"));
        assert!(!raster_matches("image/apng", b"GIF89a"));
    }

    #[test]
    fn an_unlabelled_image_is_read_by_its_signature_and_only_as_raster() {
        let png = b"\x89PNG\r\n\x1a\n....";
        assert_eq!(raster_type("application/octet-stream", png), Some("image/png"));
        assert_eq!(raster_type("", b"GIF89a...."), Some("image/gif"));
        assert_eq!(raster_type("image/apng", png), Some("image/apng"));
        assert_eq!(raster_type("application/octet-stream", b"<svg xmlns='http://www.w3.org/2000/svg'/>"), None);
        assert_eq!(raster_type("application/octet-stream", b"<html>"), None);
        assert_eq!(raster_type("image/png", b"GIF89a...."), None, "a declared type is not overridden");
        assert_eq!(raster_type("image/svg+xml", png), None);
        assert_eq!(raster_type("text/html", png), None);
    }

    /// misskey.io's `.apng` custom emoji arrive as `application/octet-stream` with PNG bytes.
    #[test]
    fn an_animated_png_sent_as_octet_stream_is_read() {
        use std::{
            io::{BufRead, BufReader, Write},
            net::TcpListener,
        };
        for (content_type, body, read) in [
            ("application/octet-stream", &b"\x89PNG\r\n\x1a\nacTL"[..], true),
            ("application/octet-stream", &b"<svg xmlns='http://www.w3.org/2000/svg'/>"[..], false),
            ("text/html", &b"\x89PNG\r\n\x1a\nacTL"[..], false),
        ] {
            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let url = url::Url::parse(&format!("http://{}/e.apng", listener.local_addr().unwrap())).unwrap();
            let server = std::thread::spawn(move || {
                let (mut stream, _) = listener.accept().unwrap();
                let mut reader = BufReader::new(&stream);
                let mut line = String::new();
                while reader.read_line(&mut line).unwrap() > 0 && line != "\r\n" {
                    line.clear();
                }
                drop(reader);
                write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: {content_type}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n", body.len()).unwrap();
                let _ = stream.write_all(body);
            });
            let result = fetch_image_up_to(&url, 0, &[url.origin().ascii_serialization()], LIMIT);
            assert_eq!(result.is_ok(), read, "{content_type}");
            server.join().unwrap();
        }
    }
}
