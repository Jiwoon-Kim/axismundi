use crate::{
    Error,
    http::{Client, Credentials, checked_http_url},
};

const LIMIT: u64 = 2 * 1024 * 1024;

/// Public image bytes only. No authentication, cookies, or persistent cache.
pub fn read_public_image(url: &str, follow_redirects: bool) -> Result<Vec<u8>, Error> {
    let address = checked_http_url(url)?;
    if address.scheme() != "https" {
        return Err(Error::Shape("Image URL must use HTTPS".into()));
    }
    fetch_image(&address, if follow_redirects { 3 } else { 0 })
}

fn fetch_image(address: &url::Url, max_hops: u8) -> Result<Vec<u8>, Error> {
    let client = Client::without_redirects(Credentials {
        user: String::new(),
        secret: String::new(),
    });
    let mut current = address.clone();
    let mut hops = 0;
    let mut response = loop {
        let response = client
            .agent
            .get(current.as_str())
            .header(
                "Accept",
                "image/png, image/jpeg, image/gif, image/webp, image/avif, image/bmp",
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
    let mime = response
        .headers()
        .get("Content-Type")
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.split(';').next())
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();
    if !matches!(
        mime.as_str(),
        "image/png" | "image/jpeg" | "image/gif" | "image/webp" | "image/avif" | "image/bmp"
    ) {
        return Err(Error::Shape("Unsupported raster image type".into()));
    }
    let bytes = response
        .body_mut()
        .with_config()
        .limit(LIMIT)
        .read_to_vec()
        .map_err(|_| Error::Shape("Image is too large or could not be read".into()))?;
    if !raster_matches(&mime, &bytes) {
        return Err(Error::Shape(
            "Image bytes do not match their declared type".into(),
        ));
    }
    Ok(bytes)
}

fn raster_matches(mime: &str, bytes: &[u8]) -> bool {
    match mime {
        "image/png" => bytes.starts_with(b"\x89PNG\r\n\x1a\n"),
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
            let result = fetch_image(&address, 3);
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
        assert!(read_public_image(url.as_str(), true).is_err());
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
        assert!(fetch_image(&url, 0).is_err());
        server.join().unwrap();
    }

    #[test]
    fn rejects_svg_even_when_labelled_as_raster() {
        assert!(!raster_matches(
            "image/png",
            b"<svg xmlns='http://www.w3.org/2000/svg'/>"
        ));
        assert!(!raster_matches("image/svg+xml", b"<svg/>"));
        assert!(raster_matches("image/gif", b"GIF89a"));
    }
}
