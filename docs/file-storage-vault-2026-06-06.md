# File Storage System

Implemented a central document vault for RR Travels customer files.

## Supported Documents

- Passport
- CNIC
- Visa documents
- Ticket PDFs
- Hotel vouchers

## Features

- Central `File Vault` module in the sidebar
- Customer-based upload
- Search by customer, phone, email, title, or file name
- Filter by document type
- Authenticated preview links
- Authenticated download links
- Version history per document
- Admin/Manager can upload new versions
- Customer profile document vault continues to work

## Backend

- `GET /api/documents`
- `POST /api/documents`
- `GET /api/documents/{documentId}/preview`
- `GET /api/documents/{documentId}/download`
- `GET /api/documents/{documentId}/versions`
- `POST /api/documents/{documentId}/versions`

## Database

- Adds `customer_documents.current_version`
- Adds `customer_document_versions`
- Version records keep file name, path, MIME type, size, notes, uploader, and timestamps.

## Deployment

Run migrations and rebuild frontend assets during deployment.
