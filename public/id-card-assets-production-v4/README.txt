RR Travels CRM Employee Card - Production Assets V4
====================================================

These files are built from the user's RAW PNG assets with precise pixel edits only.
No generative redesign, resizing, flattening, or artwork recreation was used.

CRM production files:
- front-background.png
- front-overlay-production.png
- back-background.png
- back-overlay-production.png

Front overlay changes:
- built-in employee placeholder removed from INSIDE the original photo frame
- built-in sample QR removed from INSIDE the original QR frame
- five data-line tails shortened so they do not run over the right-side travel graphic
- logo, frame, labels, AGENT artwork and all other supplied graphics unchanged

Back overlay changes:
- phone/email/website text recolored from navy to white for readability
- icons and all other supplied artwork unchanged
- no duplicate HTML text layer should be added in CRM

Required CRM layer order:
FRONT:
  front-background
  employee photo
  front-overlay-production
  dynamic employee values
  secure QR

BACK:
  back-background
  back-overlay-production

Do not add white masks, gradient readability panels, notch CSS, duplicate contact text,
or another merged front image.
