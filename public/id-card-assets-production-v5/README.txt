RR Travels CRM Employee Card - Production V5
================================================

Purpose:
Fix the remaining problems caused by text/lines/AGENT/sample QR being baked into
the old transparent overlays.

Production assets:
- front-background.png
- front-overlay-structural.png
- back-background.png
- back-overlay-structural.png

Front structural overlay retains:
- RR Travels logo
- original portrait frame
- all top artwork

Front structural overlay removes:
- dummy portrait
- all five baked label/value lines
- baked AGENT / RR TRAVELS footer copy
- baked sample QR

CRM must render these dynamically at controlled smaller sizes:
NAME, EMPLOYEE ID, DESIGNATION, DEPARTMENT, ISSUE DATE,
AGENT footer, employee photo, secure QR.

Back structural overlay retains:
- RR Travels logo
- slogan
- icons
- decorative separators

Back structural overlay removes:
- three oversized baked instruction paragraphs
- oversized baked phone/email/website text

CRM must render smaller body copy and contact text directly.
Do not add white masks, glow, drop-shadows, duplicate text layers, or notch CSS.

Layer order:
FRONT: background -> employee photo -> structural overlay -> dynamic rows/footer/QR
BACK:  background -> structural overlay -> dynamic copy/contact text
