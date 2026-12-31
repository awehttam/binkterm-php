# Upgrading to 1.11.1

Make sure you have a current backup of your database and files before upgrading.

## Table of Contents

- [Summary of Changes](#summary-of-changes)
- [Netmail File Attachments](#netmail-file-attachments)
- [BinkP Sessions](#binkp-sessions)
- [Dependency Updates](#dependency-updates)
- [BBS Directory Website Links](#bbs-directory-website-links)
- [Message Search](#message-search)
- [Registration Screening](#registration-screening)
- [Terminal Code Sign-in](#terminal-code-sign-in)
- [Translations and User Guide](#translations-and-user-guide)
- [Upgrade Instructions](#upgrade-instructions)
  - [From Git](#from-git)
  - [Using the Installer](#using-the-installer)
  - [Using Docker](#using-docker)

## Summary of Changes

### Netmail File Attachments

- **Security fix:** a netmail file attach can now only deliver a file sent by the same system as the netmail. Previously it could deliver another system's file, including a pending mail packet.
- Files still waiting in the inbound directory at the time of the upgrade are not attached to netmail.
- File attaches whose subject is a DOS or Windows path are now delivered on Linux and other non-Windows hosts.

### BinkP Sessions

- Active BinkP sessions older than 6 hours are now marked as failed automatically, so orphaned entries no longer stay in the **Active BinkP Sessions** list on the admin dashboard.
- The BinkP server now enforces its read timeout explicitly. Connections that opened a socket and never sent anything could previously leave a server child process blocked indefinitely; they are now dropped and logged as failed after the configured BinkP timeout (300 seconds by default).
- When a remote system refuses a BinkP handshake with a busy or error message (for example "Too many servers"), BinktermPHP no longer sends that same message back to the remote. The failed session is still logged.

### Dependencies

- Newer releases of PHPMailer, Twig and PHPUnit are now required, because earlier releases have published security advisories. Git installations must run `composer update`.

### BBS Directory

- Website addresses entered without a prefix such as `http://` now link to the external site.

### Message Search

- Echomail and netmail searches now find messages that contain all of the words entered, in any order. Put text in double quotes to search for an exact phrase.

### Registration Screening

- A new, optional signal checks signup addresses against a downloaded list of addresses that recently attacked honeypots. It is on by default for new screening setups. If you have already saved screening settings, it stays off until you save them again.

### Terminal Code Sign-in

- Users can sign in to the terminal server with an emailed code or an authenticator app code instead of their password, and can block password sign-in over plain Telnet.
- Changing the account email address, and changing PacketBBS radio login, now require the current password.

### Translations and User Guide

- The user guide is now available in Russian.
- Parts of the Russian and German interface that appeared in English are now translated.
- The user guide in every language now gives the correct steps for writing a netmail and registering a MeshCore radio.

---

## Netmail File Attachments

A netmail file attach names its file in the subject line. BinktermPHP looked for that name among all files in the inbound directory without checking which system had sent the file. A netmail could therefore claim a file that another system had sent, including a mail packet that had not yet been processed. When two files had the same name, the recipient could also be given the older one by mistake.

BinktermPHP now records which system delivered each received file, in a `.receipts` subdirectory of the inbound directory. A file is attached only if it arrived in the same session as the netmail, or if both arrived in password-authenticated sessions from the same address. Mail packets, packet bundles and TIC files are never attached.

Files received before the upgrade have no such record. If netmail packets are waiting to be processed, run `php scripts/process_packets.php` before upgrading so that their attachments are delivered. A file that is not attached is handled like any other unclaimed inbound file: after a day it is moved to `data/inbound/unprocessed/`, or deleted if `BINKP_DELETE_UNPROCESSED_FILES` is enabled. The same applies to a packet copied into the inbound directory by hand, since no system delivered it.

Some software puts the full path of the file in the subject, such as `C:\OUTBOUND\FILE.ZIP`. On Linux and other non-Windows hosts, BinktermPHP did not find the file for such a subject, so the netmail arrived without its attachment. Only the file name is now used, and a leading drive letter is ignored.

## BinkP Sessions

The admin dashboard and the BinkP sessions page list sessions whose status is `active`. When a BinkP server process is restarted or killed mid-session, its log entry can remain `active`. Orphaned entries were previously detected only by checking whether the recorded process ID was still running, and a process ID reused by an unrelated process made an orphaned entry look alive indefinitely. Any session still marked `active` after 6 hours is now treated as orphaned and marked `failed`, regardless of its process ID.

Separately, a peer that connected and then sent nothing could leave the forked BinkP handler process blocked indefinitely: after the BinkP timeout expired, the handshake failure diagnostics peeked at the socket in blocking mode, which never returns when the peer has sent nothing. The diagnostics now peek only when data is pending, and frame reads wait for data with an explicit timeout equal to the configured BinkP timeout. Handler processes already stuck from before the upgrade exit when the BinkP server is restarted.

Previously, when a remote mailer ended the handshake with a busy (`M_BSY`) or error (`M_ERR`) message, the outgoing session answered with an `M_ERR` repeating the remote's own message. The remote already knows why it refused the session, so the echo was redundant and made logs misleading. An `M_ERR` is now sent only for handshake failures that BinktermPHP detects itself, such as an authentication failure.

## Dependency Updates

The minimum versions of three Composer packages have been raised to releases without known security advisories:

- PHPMailer, used to send email: 7.4, up from 6.8. Composer also refuses to install the older releases on a fresh dependency resolution, which made Docker image builds fail.
- Twig, used to render web pages: 3.32.1, up from 3.7.
- PHPUnit, used only for development tests: 10.5.62, up from 10.0.

On a Git installation, run `composer update` before `php scripts/setup.php`. The setup script does not install or update Composer packages. Docker installations get the new versions when the image is rebuilt.

## BBS Directory Website Links

A BBS Directory entry whose website was stored as a bare hostname, such as `bbs.example.com`, produced a link relative to your own site. BinktermPHP now adds `http://` to a website address that does not start with `http://`, `https://`, `ftp://`, `gopher://`, `gemini://`, `telnet://`, `ssh://` or `mailto:`. This applies to existing entries when they are displayed, and to entries as they are saved or imported.

## Message Search

A search for several words used to match only messages containing that exact text, so `moscow drone attack` did not find a message titled "Drone attack on Moscow". Each word must now appear in the subject, the message body or the sender name, but the words no longer need to be next to each other or in the order typed. A word also matches inside longer words: `attack` matches "attacked".

To search for an exact phrase, enclose it in double quotes, as in `"drone attack"`. The subject and body fields of the advanced search follow the same rules; the sender name and message ID fields still match the text exactly as entered. PacketBBS searches behave the same way as web searches.

The upgrade adds a database index on the echomail sender name to support these searches. New echomail cannot be written while the index is being built, which can take a while on a large message base, so upgrade at a quiet time.

## Registration Screening

Registration screening can now match a signup's IP address against [NetAPI's compromised IP list](https://netapi.com/compromised-ips/) (CC BY 4.0), which holds IPv4 addresses that attacked NetAPI's honeypots in the last 48 hours. Unlike the Spamhaus lookup, it works with any DNS resolver. IPv6 signups never match.

The signal is on by default for new screening setups, and runs only while registration screening itself is turned on. If you have already saved screening settings, it stays off until you save them again: under **Admin → BBS Settings → Registration Screening**, **Known attacker address** is shown ticked, and saving turns it on. Clear the box first to leave it off. Its default weight is 30, the same as the default threshold, so in `enforce` mode a match alone holds the signup for review. Screening never rejects a signup. Some listed addresses are shared by many people, who would have to wait for approval.

The binkp scheduler downloads the list from netapi.com every 6 hours while the signal is enabled.

## Terminal Code Sign-in

Plain Telnet sends your username and password across the network in clear text. Users can now sign in to the terminal server with a one-time code instead, after turning a method on under **Settings -> Account -> Terminal Sign-in**:

- **Emailed code.** The BBS sends a confirmation code to the account's email address first, and sign-in codes go only to that confirmed address. This needs working SMTP settings.
- **Authenticator app.** A 6-digit code from an authenticator app, set up in the web interface.

At the terminal, press Enter at the password prompt and choose a method. A user with a method turned on can also block password sign-in over plain Telnet; web, SSH and TLS Telnet still accept the password. A code keeps the password off the network, but a plain Telnet session remains unencrypted.

The feature is on by default and each user opts in. Sysops can turn it off under **Admin -> BBS Settings -> Features**.

Two related changes affect all users, including those who do not use code sign-in:

- Changing the account email address now requires the current password.
- PacketBBS radio login and terminal sign-in share one authenticator app entry, so setting up a new entry replaces it for both. Setting up or turning off PacketBBS radio login now requires the current password. Existing PacketBBS entries keep working.

## Translations and User Guide

Users whose language is Russian previously saw the English user guide. The **User Guide** page now shows them a Russian one.

In the Russian interface, the following appeared in English and are now translated: the About page and footer, including **House Rules**; the "page not found", "registration required", access denied and disabled feature messages; the RLogin doors configuration page and the door editor help text; and the process manager panel. Labels for the shoutbox, netmail and echomail now match the wording used elsewhere in the web and terminal interfaces. In the German interface, the netmail **Compose** button and the About page heading are now in German.

The user guide told readers to click a compose link in the navigation bar to send netmail. It now directs them to the **Netmail** page, where the compose button is. The MeshCore radio steps now use the button's actual name, **Add Radio** in English.

## Upgrade Instructions

Before upgrading, process any waiting inbound packets so that their [netmail file attachments](#netmail-file-attachments) are delivered:

```bash
php scripts/process_packets.php
```

On Docker, run it inside the running container instead:

```bash
docker compose exec -u binkterm binkterm php scripts/process_packets.php
```

### From Git

```bash
git pull
composer update
php scripts/setup.php
scripts/restart_daemons.sh
```

### Using the Installer

Download the latest installer from the [BinktermPHP website](https://lovelybits.org/binktermphp) and run it. The installer handles file replacement, runs setup, and restarts all daemons automatically — no manual steps required.

### Using Docker

Pull the new source, rebuild the image, and recreate the containers. `RUN_SETUP=true` runs `scripts/setup.php`, including database migrations, as the new container starts:

```bash
git pull
docker compose build
RUN_SETUP=true docker compose up -d
docker compose logs -f binkterm
```

Wait for `Setup completed` in the log, then press Ctrl+C and recreate the container without the flag:

```bash
docker compose up -d
```

The container keeps `RUN_SETUP=true` until it is recreated, so without this last command setup runs again on every restart. If setup fails, the container restarts and retries; the log shows the error.
