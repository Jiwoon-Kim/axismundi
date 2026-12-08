# Microsoft Store — notes for certification (draft)

<!-- Paste the "Notes for certification" block into Partner Center > Submission > Submission options.
     The Application Password is entered there by the owner; it is never written in this file.
     Checked 2026-12-09 (read-only, staging): user tester (author) manages Actor @test (Person, public,
     77b00406-…); the C2S session lists it as the one Actor tester may act as. -->

## Notes for certification

```txt
Axismundi Client is a proof-of-concept desktop client for ActivityPub, built to work with a
WordPress site that runs the Axismundi plugins. It has no account or server of its own: it
connects to servers the user chooses.

Scope of this release: reading is the verified path. Writing is limited to uploading media to
WordPress and liking/unliking ActivityPub objects.

Test connection
  Server:    https://designbusan.ai.kr
  Username:  tester
  Password:  <Application Password>   (a WordPress Application Password, not a site login)

How to connect
  1. Open Settings > Connections > Add a connection.
  2. Enter the server address and choose Discover.
  3. Sign in with the username and Application Password above.

What to try
  1. WordPress: open Posts and Media. Upload an image from Media.
  2. ActivityPub: the account acts as the Actor @test. Open ActivityPub > Shared inbox (the
     site's public feed), open any post, choose Like, then choose it again to undo.
     Uploads and likes from this account are fine: it exists for this review.

Not covered by this test account
  Mail, Contacts and Files use JMAP and need the user's own JMAP server. The client side has been
  tested against a Stalwart server; no public JMAP test server is provided for this review.
```

## Restricted capability: runFullTrust

```txt
Axismundi Client is a Win32 desktop app built with Tauri (Rust + WebView2) and packaged as MSIX.
runFullTrust is required to run its desktop executable. It stores saved sign-ins in Windows
Credential Manager.
```
