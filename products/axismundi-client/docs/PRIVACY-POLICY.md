# Axismundi — Privacy Policy (draft)

<!-- Draft for the Microsoft Store listing. Hosted for now on designbusan.ai.kr (owner decision 2026-12-08).
     Every statement below must stay true of the shipped build; re-check it before each Store submission. -->

Last updated: 2026-12-08

Axismundi is a desktop client for servers you choose: WordPress sites, JMAP mail servers and ActivityPub
servers. It has no account of its own and no server of its own.

## What the app stores, and where

- **Connections you add** (server address, user name, which Actor or account you selected) are kept in the
  app's data folder on your computer.
- **Passwords** (WordPress Application Passwords, JMAP passwords) are kept only in Windows Credential
  Manager. They are not written to the app's data folder.
- **Cached content** (mail, posts, ActivityPub objects you opened, drafts you have not sent) is kept in the
  app's data folder so the app can show it offline.

Removing a connection in the app deletes its password from Credential Manager. It does not revoke anything on
the server: to revoke a WordPress Application Password, do so on the WordPress site. Remove your connections
before uninstalling; passwords left in Credential Manager can also be deleted there.
<!-- Unverified: what uninstalling an MSIX build removes from the data folder. Measure on the packaged build
     before adding a sentence about it. -->


## What the app sends, and to whom

- The app talks only to the servers you connect it to, and to the ActivityPub servers whose content you open.
  What you send to your own servers (mail, posts, likes) is governed by those servers' own policies.
- When you open ActivityPub content, the app may read it directly from the server that published it, and
  images are loaded from the server that hosts them. Those servers see your IP address, as a web browser's
  request would show it.
- The app does not collect analytics, usage statistics or crash reports, and sends nothing to the developer.

## Contact

Questions about this policy: kimjiwoon1120@gmail.com
