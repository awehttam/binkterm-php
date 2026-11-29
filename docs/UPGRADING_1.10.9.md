# Upgrading to 1.10.9

Make sure you have a current backup of your database and files before upgrading.

## Table of Contents

- [Summary of Changes](#summary-of-changes)
- [Upgrade Instructions](#upgrade-instructions)
  - [From Git](#from-git)
  - [Using the Installer](#using-the-installer)
  - [Using Docker](#using-docker)

## Summary of Changes

Changes for this release will be listed here, grouped by feature area.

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
