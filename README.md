# Routsy Analytics Plugin

Visitor tracking and analytics for Routsy Framework — similar to Google Analytics.

## Features
- Page view tracking via JS beacon + pixel fallback
- Unique visitor & session detection
- Browser, OS, device detection
- Top pages, top referrers
- Real-time online counter
- Admin dashboard at `/admin/analytics`
- Anonymized IP (SHA256 only)

## Install
```bash
php bin/routsy install:plugin routsy/plugin-analytics
```

## Usage
Add to your layout `<head>`:
```html
<script async src="/analytics/track.js"></script>
```
