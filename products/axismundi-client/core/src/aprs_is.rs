use serde::Serialize;

// Development app identifier for receive-only testing, not a user's callsign.
pub const RECEIVE_ONLY_LOGIN: &str = "AXISMUNDI";
pub const MAX_LINE: usize = 512;

pub fn radius_filter(lat: f64, lon: f64, km: u16) -> Result<String, &'static str> {
    if !(-90.0..=90.0).contains(&lat) || !(-180.0..=180.0).contains(&lon) || !(1..=500).contains(&km) {
        return Err("Latitude, longitude or radius is outside the allowed range.");
    }
    let decimal = |value| format!("{value:.8}").trim_end_matches('0').trim_end_matches('.').to_owned();
    Ok(format!("r/{}/{}/{km}", decimal(lat), decimal(lon)))
}

pub fn login(version: &str, lat: f64, lon: f64, km: u16) -> Result<String, &'static str> {
    if version.is_empty() || !version.bytes().all(|b| b.is_ascii_graphic()) {
        return Err("Invalid app version.");
    }
    let filter = radius_filter(lat, lon, km)?;
    let line = format!("user {RECEIVE_ONLY_LOGIN} pass -1 vers AxismundiClient {version} filter {filter}\r\n");
    if line.len() > MAX_LINE { return Err("Login line is too long."); }
    Ok(line)
}

#[derive(Clone, Debug, Serialize)]
#[serde(tag = "type", rename_all = "camelCase")]
pub enum Line {
    Comment { text: String },
    LoginResponse { call: String, verified: bool, server: String },
    Packet { packet: Packet },
}

#[derive(Clone, Debug, Serialize)]
pub struct Packet {
    pub raw: String,
    pub lossy: bool,
    pub truncated: bool,
    pub source: String,
    pub destination: String,
    pub path: Vec<String>,
    pub info: String,
    pub kind: Kind,
    pub origin: Origin,
}

/// How the packet reached APRS-IS, read from the q construct in the path (aprs-is.net/q.aspx).
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(tag = "type", rename_all = "camelCase")]
pub enum Origin {
    /// qAR, qAr, qAo: gated from RF; `igate` is the callsign after the q construct.
    Radio { igate: String },
    /// qAC, qAX, qAU: sent to the server directly over a connection; `server` follows.
    Internet { server: String },
    /// qAO is "gated from RF without messaging" from a client, or "non-gated" from a server: not claimed as RF.
    Gateway { via: String },
    Unknown,
}

fn origin(path: &[String]) -> Origin {
    let Some(at) = path.iter().position(|hop| hop.len() == 3 && hop.starts_with('q')) else { return Origin::Unknown; };
    let Some(next) = path.get(at + 1).cloned() else { return Origin::Unknown; };
    match path[at].as_str() {
        "qAR" | "qAr" | "qAo" => Origin::Radio { igate: next },
        "qAC" | "qAX" | "qAU" => Origin::Internet { server: next },
        "qAO" => Origin::Gateway { via: next },
        _ => Origin::Unknown,
    }
}

#[derive(Clone, Debug, Serialize)]
pub struct Coordinates {
    pub latitude: f64,
    pub longitude: f64,
}

/// The position part shared by position reports, Objects and Items (APRS 1.2 chapters 8, 9 and 11).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Report {
    pub coords: Option<Coordinates>,
    pub compressed: bool,
    pub ambiguous: bool,
    pub symbol_table: Option<char>,
    pub symbol: Option<char>,
    pub comment: String,
}

#[derive(Clone, Debug, Serialize)]
#[serde(tag = "type", rename_all = "camelCase", rename_all_fields = "camelCase")]
pub enum Kind {
    Position { messaging: bool, timestamp: Option<String>, report: Report },
    /// `;` + a 9-character name (trailing spaces trimmed) + `*` live or `_` killed + a 7-character timestamp.
    Object { name: String, live: bool, timestamp: String, report: Report },
    /// `)` + a 3–9 character name ended by `!` live or `_` killed; no timestamp.
    Item { name: String, live: bool, report: Report },
    Status { timestamp: Option<String>, text: String },
    Message { addressee: String, text: String, id: Option<String> },
    Ack { addressee: String, id: String },
    Rej { addressee: String, id: String },
    MicE, Weather, RawGps, Telemetry, ThirdParty, Capabilities, Query,
    Other { identifier: Option<char> },
    Unparsed,
}

pub fn parse_line(bytes: &[u8], truncated: bool) -> Line {
    let decoded = String::from_utf8_lossy(bytes);
    let lossy = matches!(decoded, std::borrow::Cow::Owned(_));
    let raw = decoded.into_owned();
    if let Some(comment) = raw.strip_prefix('#') {
        let fields: Vec<_> = comment.split_ascii_whitespace().collect();
        if !truncated && !lossy
            && let ["logresp", call, response, "server", server, ..] = fields.as_slice()
            && let "verified" | "unverified" = response.trim_end_matches(',')
        {
            return Line::LoginResponse { call: (*call).into(), verified: response.trim_end_matches(',') == "verified", server: (*server).into() };
        }
        return Line::Comment { text: raw };
    }
    let mut packet = Packet { raw, lossy, truncated, source: String::new(), destination: String::new(),
        path: Vec::new(), info: String::new(), kind: Kind::Unparsed, origin: Origin::Unknown };
    if let Some((header, info)) = packet.raw.split_once(':')
        && let Some((source, rest)) = header.split_once('>')
        && !source.is_empty()
    {
        let mut address = rest.split(',');
        if let Some(destination) = address.next().filter(|s| !s.is_empty()) {
            packet.source = source.into();
            packet.destination = destination.into();
            packet.path = address.map(str::to_owned).collect();
            packet.origin = origin(&packet.path);
            packet.info = info.into();
            packet.kind = if truncated { Kind::Unparsed } else { interpret(info) };
        }
    }
    Line::Packet { packet }
}

fn interpret(info: &str) -> Kind {
    let Some(dti) = info.chars().next() else { return Kind::Other { identifier: None }; };
    let body = &info[dti.len_utf8()..];
    match dti {
        '!' | '=' | '/' | '@' => position(dti, body),
        '>' => {
            let timestamp = body.get(..7).filter(|s| s.ends_with('z') && s.as_bytes()[..6].iter().all(u8::is_ascii_digit));
            Kind::Status { timestamp: timestamp.map(str::to_owned), text: body[if timestamp.is_some() { 7 } else { 0 }..].into() }
        }
        ':' => message(body).unwrap_or(Kind::Unparsed),
        '`' | '\'' | '\x1c' | '\x1d' => Kind::MicE,
        ';' => object(body).unwrap_or(Kind::Unparsed),
        ')' => item(body).unwrap_or(Kind::Unparsed),
        '_' | '#' | '*' => Kind::Weather,
        '$' => Kind::RawGps, 'T' => Kind::Telemetry, '}' => Kind::ThirdParty,
        '<' => Kind::Capabilities, '?' => Kind::Query,
        _ => Kind::Other { identifier: Some(dti) },
    }
}

fn position(dti: char, body: &str) -> Kind {
    let (timestamp, body) = if matches!(dti, '/' | '@') {
        (body.get(..7).map(str::to_owned), body.get(7..).unwrap_or(""))
    } else { (None, body) };
    Kind::Position { messaging: matches!(dti, '=' | '@'), timestamp, report: report(body) }
}

fn object(body: &str) -> Option<Kind> {
    let name = body.get(..9)?;
    let live = match body.as_bytes().get(9)? { b'*' => true, b'_' => false, _ => return None };
    let timestamp = body.get(10..17)?.to_owned();
    Some(Kind::Object { name: name.trim_end().to_owned(), live, timestamp, report: report(body.get(17..)?) })
}

fn item(body: &str) -> Option<Kind> {
    let end = body.char_indices().take(10).find(|&(_, c)| c == '!' || c == '_').map(|(i, _)| i)?;
    if !(3..=9).contains(&end) { return None; }
    Some(Kind::Item { name: body[..end].to_owned(), live: body.as_bytes()[end] == b'!', report: report(&body[end + 1..]) })
}

fn report(body: &str) -> Report {
    let compressed = body.as_bytes().first().is_some_and(|b| matches!(b, b'/' | b'\\') || b.is_ascii_alphabetic());
    let plain = body.get(..19).filter(|s| s.is_ascii() && s.as_bytes()[0].is_ascii_digit());
    let coords = plain.and_then(|s| Some(Coordinates {
        latitude: coordinate(&s[..8], 2, 90.0, b'N', b'S')?,
        longitude: coordinate(&s[9..18], 3, 180.0, b'E', b'W')?,
    }));
    Report { coords, compressed,
        ambiguous: plain.is_some_and(|s| s[..8].contains(' ') || s[9..18].contains(' ')),
        symbol_table: plain.map(|s| s.as_bytes()[8] as char), symbol: plain.map(|s| s.as_bytes()[18] as char),
        comment: plain.map_or("", |_| &body[19..]).into() }
}

fn coordinate(s: &str, digits: usize, limit: f64, positive: u8, negative: u8) -> Option<f64> {
    let (n, hemisphere) = s.split_at(s.len() - 1);
    let sign = match hemisphere.as_bytes()[0] { b if b == positive => 1.0, b if b == negative => -1.0, _ => return None };
    let (degrees, minutes) = n.split_at(digits);
    if !degrees.bytes().all(|b| b.is_ascii_digit()) || minutes.as_bytes()[2] != b'.'
        || !minutes.bytes().enumerate().all(|(i, b)| i == 2 || b == b' ' || b.is_ascii_digit()) { return None; }
    let degrees: f64 = degrees.parse().ok()?;
    let minutes: f64 = minutes.replace(' ', "0").parse().ok()?;
    let value = degrees + minutes / 60.0;
    (minutes < 60.0 && value <= limit).then_some(sign * value)
}

fn message(body: &str) -> Option<Kind> {
    let addressee = body.get(..9)?.trim().to_owned();
    let text = body.get(9..)?.strip_prefix(':')?;
    let number = |s: &str| (1..=5).contains(&s.len()) && s.bytes().all(|b| b.is_ascii_alphanumeric());
    if let Some(id) = text.strip_prefix("ack").filter(|s| number(s)) {
        return Some(Kind::Ack { addressee, id: id.into() });
    }
    if let Some(id) = text.strip_prefix("rej").filter(|s| number(s)) {
        return Some(Kind::Rej { addressee, id: id.into() });
    }
    let (text, id) = text.rsplit_once('{').filter(|(_, id)| number(id)).map_or((text, None), |(text, id)| (text, Some(id.into())));
    Some(Kind::Message { addressee, text: text.into(), id })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn kind(info: &str) -> Kind {
        let Line::Packet { packet } = parse_line(format!("TEST1>APRS,TCPIP*,qAC,T2TEST:{info}").as_bytes(), false) else { panic!() };
        packet.kind
    }

    #[test]
    fn positions_and_other_packet_types() {
        let Kind::Position { report: Report { coords: Some(c), symbol_table: Some('/'), symbol: Some('-'), .. }, .. } =
            kind("!4903.50N/07201.75W-Test 001234") else { panic!() };
        assert!((c.latitude - 49.0583333).abs() < 1e-6 && (c.longitude + 72.0291667).abs() < 1e-6);
        assert!(matches!(kind("@092345/4903.50N/07201.75W>Test1234"), Kind::Position { messaging: true, timestamp: Some(t), .. } if t == "092345/"));
        assert!(matches!(kind("!4903.  N/07201.75W-"), Kind::Position { report: Report { ambiguous: true, coords: Some(c), .. }, .. } if (c.latitude - 49.05).abs() < 1e-6));
        assert!(matches!(kind("=/5L!!<*e7>7P["), Kind::Position { report: Report { compressed: true, coords: None, .. }, .. }));
        assert!(matches!(kind("!9060.00N/18001.00W-"), Kind::Position { report: Report { coords: None, .. }, .. }));
        assert!(matches!(kind(":WU2Z     :Testing{003"), Kind::Message { addressee, id: Some(id), .. } if addressee == "WU2Z" && id == "003"));
        assert!(matches!(kind(":KB2ICI-14:ack003"), Kind::Ack { id, .. } if id == "003"));
        assert!(matches!(kind(":KB2ICI-14:rej003"), Kind::Rej { id, .. } if id == "003"));
        assert!(matches!(kind(">092345zNet Control Center"), Kind::Status { timestamp: Some(t), .. } if t == "092345z"));
        assert!(matches!(kind("'ignored"), Kind::MicE));
        // APRS 1.2 chapter 11 examples.
        assert!(matches!(kind(";LEADER   *092345z4903.50N/07201.75W>088/036"),
            Kind::Object { name, live: true, timestamp, report: Report { coords: Some(_), .. } } if name == "LEADER" && timestamp == "092345z"));
        assert!(matches!(kind(";LEADER   _092345z4903.50N/07201.75W>088/036"), Kind::Object { live: false, .. }));
        assert!(matches!(kind(")AID#2!4903.50N/07201.75WA"), Kind::Item { name, live: true, report: Report { coords: Some(_), .. } } if name == "AID#2"));
        assert!(matches!(kind(")AID#2_4903.50N/07201.75WA"), Kind::Item { live: false, .. }));
        // An Object heard on the live feed (2027-01-01): a repeater described by its operator.
        assert!(matches!(kind(";ER-DS5NFO*111111z3513.58N112834.35E0438.980MHz T136 R16k KOREA EchoLink CLUB DS5NFO"),
            Kind::Object { name, report: Report { coords: Some(c), comment, .. }, .. }
            if name == "ER-DS5NFO" && (c.latitude - 35.2263).abs() < 1e-3 && (c.longitude - 128.5725).abs() < 1e-3 && comment.starts_with("438.980MHz")));
        assert!(matches!(kind(";short"), Kind::Unparsed));
    }

    #[test]
    fn the_q_construct_tells_radio_from_internet() {
        let of = |path: &str| { let Line::Packet { packet } = parse_line(format!("TEST1>APRS,{path}:>x").as_bytes(), false) else { panic!() }; packet.origin };
        assert_eq!(of("WIDE1*,qAR,IGATE-10"), Origin::Radio { igate: "IGATE-10".into() });
        assert_eq!(of("TCPIP*,qAC,T2TEST"), Origin::Internet { server: "T2TEST".into() });
        assert_eq!(of("qAO,IGATE"), Origin::Gateway { via: "IGATE".into() });
        assert_eq!(of("WIDE2-1"), Origin::Unknown);
        assert_eq!(of("TCPIP*,qAC"), Origin::Unknown);
    }

    #[test]
    fn login_comments_and_unparsed_data() {
        assert_eq!(login("0.1.0", 35.18, 129.08, 50).unwrap(),
            "user AXISMUNDI pass -1 vers AxismundiClient 0.1.0 filter r/35.18/129.08/50\r\n");
        assert_eq!(RECEIVE_ONLY_LOGIN.len(), 9);
        assert!(RECEIVE_ONLY_LOGIN.bytes().all(|b| b.is_ascii_alphanumeric()));
        assert!(radius_filter(f64::NAN, 0.0, 1).is_err());
        assert!(login("bad\r\nversion", 0.0, 0.0, 1).is_err());
        assert!(matches!(parse_line(b"# logresp AXISMUNDI unverified, server T2HK", false), Line::LoginResponse { verified: false, server, .. } if server == "T2HK"));
        assert!(matches!(parse_line(b"# Login by user not allowed", false), Line::Comment { .. }));
        assert!(matches!(parse_line(b"bad\xff", false), Line::Packet { packet } if packet.lossy && matches!(packet.kind, Kind::Unparsed)));
    }
}
