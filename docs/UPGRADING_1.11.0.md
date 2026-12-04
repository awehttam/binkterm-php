# Upgrading to 1.11

Make sure you have a current backup of your database and files before upgrading.

## Table of Contents

- [Summary of Changes](#summary-of-changes)
- [Reactions](#reactions)
- [Christmas Theme](#christmas-theme)
- [Upgrade Instructions](#upgrade-instructions)
  - [From Git](#from-git)
  - [Using the Installer](#using-the-installer)
  - [Using Docker](#using-docker)

## Summary of Changes

### Reactions

- Users can react to echomail messages and files. One reaction type, Upvote, is created by default.
- A new **Admin -> Reactions** page lets sysops add, edit and remove reaction types, turn reactions on or off, set a maximum age for new reactions, and disable reactions in individual echo areas.
- The terminal server (telnet and SSH) shows reaction totals in the echomail message list and lets users toggle a reaction from the message viewer.

### Christmas Theme

- A new Christmas theme is available: the Cyberpunk layout recolored in red, green and gold, with a faint snow overlay and a candy-stripe navbar border.

---

## Reactions

BinktermPHP now supports reactions on echomail messages and on files. Readers see an Upvote button with a count in the message reader and a compact count in the message list. Files show the same button in the file details window. Users cannot upvote their own messages or files.

The migration creates a single reaction type, Upvote. Open **Admin -> Reactions** to add further types such as a heart or a laugh, choose whether each applies to echomail, files or both, and set whether users may react to their own posts. The same page controls:

- turning reactions on or off for the whole system, for echomail only, or for files only
- a maximum age, in days, after which an item no longer accepts new reactions. The default of 0 means any age. Existing reactions on older items stay visible and can still be removed
- echo areas where reactions are disabled
- viewing who reacted to a message or file by its ID, and clearing all reactions on it

If every reaction type is deleted or deactivated, the reaction controls disappear from the message and file views.

In the terminal server, an echomail message with reactions shows a `(+N)` total in front of its subject in the message list, and the message viewer header shows a `React:` line with the count for each type. Press `U` in the viewer to toggle your reaction; if more than one reaction type is active, a list lets you choose. Reactions on files are not shown in the terminal server.

The migration adds the reaction tables and the Upvote type when `php scripts/setup.php` runs. Reaction settings and types are stored in the database, so they are managed only through **Admin -> Reactions**.

## Christmas Theme

BinktermPHP now includes a Christmas theme, `public_html/css/christmas.css`. It uses the same layout as the Cyberpunk theme with a red, green and gold palette.

The theme is part of the built-in theme list, so installations without a `config/themes.json` file will see it automatically. If your installation has a `config/themes.json` file, the new theme does not appear until you add it there:

```json
"Christmas": "/css/christmas.css"
```

Once it is listed, users can pick it in their Settings, and you can make it the default for everyone in **Admin -> Appearance -> Branding -> Default Theme**. A default theme set there takes priority over the `STYLESHEET` value in `.env`.

## Upgrade Instructions

### From Git

```bash
git pull
php scripts/setup.php
scripts/restart_daemons.sh
```

### Using the Installer

Download the latest installer from the [BinktermPHP website](https://lovelybits.org/binktermphp) and run it. The installer handles file replacement, runs setup, and restarts all daemons automatically — no manual steps required.

### Using Docker

Pull the new source, then rebuild the image and recreate the containers:

```bash
git pull
docker compose build
docker compose up -d
```
