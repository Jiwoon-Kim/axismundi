use crate::{
    Error,
    http::{Client, Credentials, checked_http_url},
};

const LIMIT: u64 = 2 * 1024 * 1024;

/// Public image bytes only. No authentication, cookies, redirects, or persistent cache.
pub fn read_public_image(url: &str) -> Result<Vec<u8>, Error> {
    let address = checked_http_url(url)?;
    if address.scheme() != "https" {
        return Err(Error::Shape("Image URL must use HTTPS".into()));
    }
    fetch_image(&address)
}

fn fetch_image(address: &url::Url) -> Result<Vec<u8>, Error> {
    let client = Client::without_redirects(Credentials {
        user: String::new(),
        secret: String::new(),
    });
    let mut response = client
        .agent
        .get(address.as_str())
        .header(
            "Accept",
            "image/png, image/jpeg, image/gif, image/webp, image/avif, image/bmp",
        )
        .call()
        .map_err(|error| Error::Transport(error.to_string()))?;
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
    fn wire_request_has_no_credentials_and_rejects_oversized_response() {
        use std::{
            io::{BufRead, BufReader, Write},
            net::TcpListener,
            time::Duration,
        };
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let url =
            url::Url::parse(&format!("http://{}/image", listener.local_addr().unwrap())).unwrap();
        assert!(read_public_image(url.as_str()).is_err());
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
        assert!(fetch_image(&url).is_err());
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
