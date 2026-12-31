use std::{
    io::{self, Read, Write},
    net::{Shutdown, TcpStream, ToSocketAddrs},
    sync::{Arc, Mutex, atomic::{AtomicBool, Ordering}},
    thread,
    time::{Duration, Instant},
};

use axismundi_client_core::aprs_is::{self, Line, MAX_LINE};
use serde::{Deserialize, Serialize};
use tauri::{Emitter, Runtime};

#[derive(Clone, Copy, Deserialize, Serialize)]
#[serde(rename_all = "camelCase")]
pub enum Region { Asia, Europe, NorthAmerica, SouthAmerica, Oceania, Worldwide }

#[derive(Serialize)]
pub struct Preset { region: Region, label: &'static str, host: &'static str }

const PRESETS: [Preset; 6] = [
    Preset { region: Region::Asia, label: "Asia", host: "asia.aprs2.net" },
    Preset { region: Region::Europe, label: "Europe / Africa", host: "euro.aprs2.net" },
    Preset { region: Region::NorthAmerica, label: "North America", host: "noam.aprs2.net" },
    Preset { region: Region::SouthAmerica, label: "South America", host: "soam.aprs2.net" },
    Preset { region: Region::Oceania, label: "Oceania", host: "aunz.aprs2.net" },
    Preset { region: Region::Worldwide, label: "Worldwide (automatic server selection)", host: "rotate.aprs2.net" },
];

#[tauri::command]
pub fn radio_regions() -> [Preset; 6] { PRESETS }

#[derive(Clone, Serialize)]
#[serde(rename_all = "camelCase")]
struct RadioStatus<'a> {
    session_id: &'a str,
    state: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    server: Option<&'a str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    verified: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    error: Option<&'a str>,
}

#[derive(Clone, Serialize)]
#[serde(rename_all = "camelCase")]
struct RadioLine<'a> { session_id: &'a str, line: Line }

#[derive(Default)]
struct Control {
    stopped: AtomicBool,
    socket: Mutex<Option<TcpStream>>,
    filter: Mutex<Option<String>>,
}

struct Worker { id: String, control: Arc<Control> }

impl Drop for Worker {
    fn drop(&mut self) {
        self.control.stopped.store(true, Ordering::Release);
        if let Some(socket) = self.control.socket.lock().unwrap().take() {
            let _ = socket.shutdown(Shutdown::Both);
        }
    }
}

#[derive(Default)]
pub struct Radio(Mutex<Option<Worker>>);

impl Radio {
    /// Ends whatever session is running, whoever started it.
    pub fn stop_all(&self) { drop(self.0.lock().unwrap().take()); }
}

#[tauri::command]
pub fn radio_start<R: Runtime>(
    app: tauri::AppHandle<R>, radio: tauri::State<'_, Radio>, session_id: String,
    region: Region, lat: f64, lon: f64, km: u16,
) -> Result<(), String> {
    let login = aprs_is::login(&app.package_info().version.to_string(), lat, lon, km)?;
    let host = PRESETS[region as usize].host;
    let mut active = radio.0.lock().unwrap();
    drop(active.take());
    let control = Arc::new(Control::default());
    let worker = Worker { id: session_id.clone(), control: control.clone() };
    thread::Builder::new().name("radio-aprs-is".into()).spawn(move || {
        let status = |state: &'static str, server: Option<&str>, verified, error: Option<&str>| {
            if !control.stopped.load(Ordering::Acquire) {
                let _ = app.emit("radio-status", RadioStatus { session_id: &session_id, state, server, verified, error });
            }
        };
        status("connecting", None, None, None);
        let result = receive(host, PORT, &login, &control, |line| {
            if let Line::LoginResponse { ref server, verified, .. } = line {
                status("loggedIn", Some(server), Some(verified), None);
            }
            if !control.stopped.load(Ordering::Acquire) {
                let _ = app.emit("radio-line", RadioLine { session_id: &session_id, line });
            }
        }, || status("connected", None, None, None));
        control.socket.lock().unwrap().take();
        match result {
            Ok(()) => status("disconnected", None, None, None),
            // Only an explicit refusal from the server is "refused"; DNS, timeouts and silent closes stay "error".
            Err(Stop::Refused(reply)) => status("refused", None, None, Some(&reply)),
            Err(Stop::Failed(error)) => status("error", None, None, Some(&error)),
        }
        control.stopped.store(true, Ordering::Release);
    }).map_err(|err| err.to_string())?;
    *active = Some(worker);
    Ok(())
}

#[tauri::command]
pub fn radio_stop(radio: tauri::State<'_, Radio>, session_id: String) {
    let mut active = radio.0.lock().unwrap();
    if active.as_ref().is_some_and(|worker| worker.id == session_id) { drop(active.take()); }
}

#[tauri::command]
pub fn radio_set_filter(radio: tauri::State<'_, Radio>, session_id: String, lat: f64, lon: f64, km: u16) -> Result<(), String> {
    let filter = aprs_is::radius_filter(lat, lon, km)?;
    let active = radio.0.lock().unwrap();
    let worker = active.as_ref().filter(|w| w.id == session_id && !w.control.stopped.load(Ordering::Acquire))
        .ok_or("Radio is disconnected.")?;
    *worker.control.filter.lock().unwrap() = Some(format!("#filter {filter}\r\n"));
    Ok(())
}

const PORT: u16 = 14580;

/// Why a session ended before the user stopped it.
#[derive(Debug, PartialEq)]
enum Stop {
    /// The server answered the login with a refusal; its words are kept verbatim.
    Refused(String),
    Failed(String),
}

impl From<String> for Stop {
    fn from(error: String) -> Self { Stop::Failed(error) }
}

fn receive(host: &str, port: u16, login: &str, control: &Control, line: impl FnMut(Line), connected: impl FnOnce()) -> Result<(), Stop> {
    let io_error = |err: io::Error| err.to_string();
    let deadline = Instant::now() + Duration::from_secs(10);
    let mut stream = None;
    let mut error = "No addresses returned by the APRS-IS server.".to_owned();
    for address in (host, port).to_socket_addrs().map_err(io_error)? {
        if control.stopped.load(Ordering::Acquire) { return Ok(()); }
        let left = deadline.saturating_duration_since(Instant::now());
        if left.is_zero() { break; }
        match TcpStream::connect_timeout(&address, left.min(Duration::from_secs(3))) {
            Ok(socket) => { stream = Some(socket); break; }
            Err(err) => error = err.to_string(),
        }
    }
    let socket = stream.ok_or(error)?;
    let result = run_socket(socket, login, control, line, connected);
    // Release the clone kept for Drop, so the connection closes as soon as the session ends.
    control.socket.lock().unwrap().take();
    result
}

fn run_socket(mut stream: TcpStream, login: &str, control: &Control, mut emit: impl FnMut(Line), connected: impl FnOnce()) -> Result<(), Stop> {
    let io_error = |err: io::Error| err.to_string();
    stream.set_read_timeout(Some(Duration::from_millis(500))).map_err(io_error)?;
    stream.set_write_timeout(Some(Duration::from_secs(2))).map_err(io_error)?;
    {
        let mut socket = control.socket.lock().unwrap();
        if control.stopped.load(Ordering::Acquire) { return Ok(()); }
        *socket = Some(stream.try_clone().map_err(io_error)?);
    }
    let deadline = Instant::now() + Duration::from_secs(15);
    let mut connected = Some(connected);
    let mut logged_in = false;
    let mut notice = None;
    let mut frame = Frame::default();
    let mut incoming = [0; 4096];
    while !control.stopped.load(Ordering::Acquire) {
        if !logged_in && Instant::now() >= deadline {
            return Err(Stop::Failed(notice.unwrap_or_else(|| "The server did not acknowledge the login.".into())));
        }
        let filter = if logged_in { control.filter.lock().unwrap().take() } else { None };
        if let Some(command) = filter { stream.write_all(command.as_bytes()).map_err(io_error)?; }
        let result = stream.read(&mut incoming);
        if control.stopped.load(Ordering::Acquire) { return Ok(()); }
        match result {
            Ok(0) => {
                if !logged_in { return Err(Stop::Failed(notice.unwrap_or_else(|| "The server closed before acknowledging the login.".into()))); }
                return Ok(());
            }
            Ok(n) => for &byte in &incoming[..n] {
                if control.stopped.load(Ordering::Acquire) { return Ok(()); }
                let Some(line) = frame.push(byte) else { continue; };
                if let Some(connected) = connected.take() {
                    connected();
                    if let Line::Comment { text } = &line
                        && rejected(text) { return Err(Stop::Refused(text.clone())); }
                    stream.write_all(login.as_bytes()).map_err(io_error)?;
                    emit(line);
                    continue;
                }
                if !logged_in {
                    match &line {
                        Line::LoginResponse { call, .. } if call.eq_ignore_ascii_case(aprs_is::RECEIVE_ONLY_LOGIN) => logged_in = true,
                        Line::Comment { text } => {
                            if rejected(text) { return Err(Stop::Refused(text.clone())); }
                            notice = Some(text.clone());
                        }
                        _ => continue,
                    }
                }
                emit(line);
            },
            Err(err) if matches!(err.kind(), io::ErrorKind::WouldBlock | io::ErrorKind::TimedOut | io::ErrorKind::Interrupted) => (),
            Err(err) => return Err(Stop::Failed(notice.filter(|_| !logged_in).unwrap_or_else(|| err.to_string()))),
        }
    }
    Ok(())
}

/// An explicit login refusal. aprsc (`src/login.c`) answers with "# Login by user not allowed",
/// "# Invalid username format, not allowed", "# Invalid login string, too few arguments" or
/// "# Invalid login command"; any other comment before `logresp` is only remembered as a notice.
fn rejected(text: &str) -> bool {
    let text = text.trim_start_matches('#').trim_start().to_ascii_lowercase();
    (text.starts_with("login") && (text.contains("not allowed") || text.contains("invalid") || text.contains("rejected")))
        || text.starts_with("invalid login") || text.starts_with("invalid username")
}

#[derive(Default)]
struct Frame { bytes: Vec<u8>, overflow: bool }

impl Frame {
    fn push(&mut self, byte: u8) -> Option<Line> {
        if byte != b'\n' {
            if self.bytes.len() < MAX_LINE - 1 { self.bytes.push(byte); } else { self.overflow = true; }
            return None;
        }
        let truncated = std::mem::take(&mut self.overflow);
        if !truncated && self.bytes.last() == Some(&b'\r') { self.bytes.pop(); }
        let line = aprs_is::parse_line(&self.bytes[..self.bytes.len().min(MAX_LINE - 2)], truncated || self.bytes.len() > MAX_LINE - 2);
        self.bytes.clear();
        Some(line)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::{io::{BufRead, BufReader}, net::TcpListener};

    #[test]
    fn ipc_fixture() {
        let line = aprs_is::parse_line(b"TEST1>APRS,TCPIP*,qAC,T2TEST:!4903.50N/07201.75W-Test", false);
        let fixture = serde_json::json!({
            "regions": radio_regions(),
            "line": RadioLine {session_id: "test", line},
            "status": RadioStatus {session_id: "test", state: "loggedIn", server: Some("T2TEST"), verified: Some(false), error: None},
        });
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/radio/radio-line.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(&path, serde_json::to_string_pretty(&fixture).unwrap() + "\n").unwrap();
        }
        assert_eq!(fixture, serde_json::from_str::<serde_json::Value>(&std::fs::read_to_string(path).unwrap()).unwrap());
    }

    #[test]
    fn session_receives_packets_and_updates_filter_on_the_same_socket() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let address = listener.local_addr().unwrap();
        let peer = thread::spawn(move || {
            let (socket, _) = listener.accept().unwrap();
            socket.set_read_timeout(Some(Duration::from_secs(4))).unwrap();
            let mut peer = BufReader::new(socket);
            peer.get_mut().write_all(b"# aprsc test\r\n").unwrap();
            let mut command = String::new();
            peer.read_line(&mut command).unwrap();
            assert!(command.starts_with("user AXISMUNDI pass -1 "));
            peer.get_mut().write_all(b"# logresp AXISMUNDI unverified, server T2TEST\r\nTEST1>APRS:>Hello\r\n").unwrap();
            command.clear();
            peer.read_line(&mut command).unwrap();
            assert_eq!(command, "#filter r/37.57/126.98/50\r\n");
        });
        let control = Control::default();
        let mut packet = false;
        run_socket(TcpStream::connect(address).unwrap(), &aprs_is::login("0.1.0", 35.18, 129.08, 50).unwrap(), &control, |line| {
            if matches!(line, Line::Packet { .. }) {
                packet = true;
                *control.filter.lock().unwrap() = Some("#filter r/37.57/126.98/50\r\n".into());
            }
        }, || {}).unwrap();
        peer.join().unwrap();
        assert!(packet);
    }

    #[test]
    fn a_refused_login_keeps_the_reply_closes_the_socket_and_does_not_retry() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        let peer = thread::spawn(move || {
            let (socket, _) = listener.accept().unwrap();
            socket.set_read_timeout(Some(Duration::from_secs(4))).unwrap();
            let mut peer = BufReader::new(socket);
            peer.get_mut().write_all(b"# aprsc test\r\n").unwrap();
            let mut command = String::new();
            peer.read_line(&mut command).unwrap();
            assert!(command.starts_with("user AXISMUNDI pass -1 "));
            peer.get_mut().write_all(b"# Login by user not allowed\r\n").unwrap();
            // The client closes its side: the next read is end of stream, not more login lines.
            assert_eq!(peer.read_line(&mut String::new()).unwrap(), 0);
            // No second attempt with another name or server reaches the listener.
            listener.set_nonblocking(true).unwrap();
            thread::sleep(Duration::from_millis(700));
            assert_eq!(listener.accept().unwrap_err().kind(), io::ErrorKind::WouldBlock);
        });
        let control = Control::default();
        let result = receive("127.0.0.1", port, &aprs_is::login("0.1.0", 35.18, 129.08, 50).unwrap(), &control, |_| {}, || {});
        assert_eq!(result, Err(Stop::Refused("# Login by user not allowed".into())));
        peer.join().unwrap();
        drop(control);
    }

    #[test]
    fn only_explicit_refusals_count_as_refused() {
        for text in ["# Login by user not allowed", "# Invalid username format, not allowed",
            "# Invalid login string, too few arguments", "# Invalid login command"] {
            assert!(rejected(text), "{text}");
        }
        for text in ["# aprsc 3.0.2-g50353cb", "# server busy", "# logresp AXISMUNDI unverified, server T2HK"] {
            assert!(!rejected(text), "{text}");
        }
    }

    #[test]
    fn overlong_frame_is_drained_before_the_next_line() {
        let mut frame = Frame::default();
        for _ in 0..2000 { assert!(frame.push(b'x').is_none()); }
        assert!(matches!(frame.push(b'\n'), Some(Line::Packet { packet }) if packet.truncated && packet.raw.len() == 510));
        for &byte in b"# next\r" { frame.push(byte); }
        assert!(matches!(frame.push(b'\n'), Some(Line::Comment { text }) if text == "# next"));
    }

    #[test]
    fn dropping_the_worker_closes_the_socket_and_releases_an_idle_read() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let address = listener.local_addr().unwrap();
        let control = Arc::new(Control::default());
        let worker = Worker { id: "test".into(), control: control.clone() };
        let receiver = thread::spawn(move || run_socket(
            TcpStream::connect(address).unwrap(), &aprs_is::login("0.1.0", 35.18, 129.08, 50).unwrap(),
            &control, |_| {}, || {},
        ));
        let (socket, _) = listener.accept().unwrap();
        socket.set_read_timeout(Some(Duration::from_secs(3))).unwrap();
        let mut peer = BufReader::new(socket);
        peer.get_mut().write_all(b"# aprsc test\r\n").unwrap();
        assert!(peer.read_line(&mut String::new()).unwrap() > 0);
        drop(worker);
        assert_eq!(peer.read_line(&mut String::new()).unwrap(), 0);
        receiver.join().unwrap().unwrap();
    }
}
