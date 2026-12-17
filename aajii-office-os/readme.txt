=== AAJII Office OS ===
Version 1.3.0 — one-click updates from GitHub, safety copy before every update. 1.2: AAJII Brand Kit theme (Sage Mist, Deep Emerald, Champagne Gold), leads from Meta/Google ad sheets, Google Ads webhook and website forms.
Team office system for AAJII Luxury Interior and GHARBANOW.

INSTALL (10 minutes)
1. WordPress Admin -> Plugins -> Add New -> Upload Plugin -> choose aajii-office-os.zip -> Install Now -> Activate.
2. Settings -> Permalinks -> click Save Changes once (makes yoursite.com/office work).
3. Open yoursite.com/office -> you are logged in as S D Sharma (founder).
4. Office OS -> Settings -> Staff -> Edit each person -> WhatsApp number + temporary password -> Save.
   Their username is the 10-digit number. They log in at yoursite.com/office.
5. Daily email report: install the free "WP Mail SMTP" plugin and connect Gmail,
   then Settings -> Office OS -> Send a test report now.

NOTES
- Data is stored in your WordPress database (table wp_aajii_docs). Hostinger backups include it.
- Staff (role "Office Staff") cannot open wp-admin; they go straight to /office.
- Remove someone: Office OS -> Settings -> Staff -> Edit -> Status Removed. Their access stops at once.
- Reset a password: Users -> click the number -> Set New Password.
- If you use LiteSpeed Cache and see old data, add /office/ to "Do Not Cache URIs".

LEADS FROM ADS (Meta / Google lead sheet)
Settings -> Office OS -> "Leads from Meta / Google ads" has a ready Apps Script with your key filled in.
Paste it in the lead sheet (Extensions -> Apps Script), run markOldRowsAsSkipped once, then setup once.
New rows reach Leads / CRM every 5 minutes with the call timer running.
