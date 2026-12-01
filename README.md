# VRAMS_Basic
### Venue Room Assignment Management System

A lightweight, standalone web-based application developed using **Laravel** and **Supabase PostgreSQL** to manage member records, attendance monitoring, and room assignments for cooperative events and seminars.

## Project Overview

VRAMS_Basic (Venue Room Assignment Management System) is designed to simplify the management of cooperative events by providing a centralized platform for importing member records, monitoring attendance, and organizing room assignments.

The system allows authorized cooperative staff to manage member information, record attendance, and monitor participation during events through a straightforward interface.

The project focuses on providing a practical and easy-to-use solution for cooperative event management while minimizing manual recordkeeping and administrative work.

## Core Features

1. **Member Record Management** – Imports and manages cooperative member records through Excel workbooks, supporting both append and replacement import operations.

2. **Attendance Monitoring** – Records and monitors member attendance using Present, Absent, and Unmarked statuses. Provides attendance summaries categorized by membership status (MIGS and Non-MIGS).

3. **Room Assignment Management** – Organizes members according to their assigned room numbers and maintains room assignment information for event management.

4. **Excel Import and Validation** – Supports structured worksheet identification, data validation, duplicate detection, import previews, and validated record handling.

5. **Attendance Dashboard** – Displays attendance statistics and summaries to help staff monitor member participation efficiently.

## Technology Stack

- **Backend:** Laravel 13
- **Programming Language:** PHP
- **Database:** Supabase PostgreSQL
- **Frontend:** Blade, HTML, CSS, JavaScript
- **Excel Processing:** Laravel Excel (Maatwebsite)
- **Development Environment:** Laravel Herd

## Project Structure

```text
vrams_basic/
│
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   └── Requests/
│   │
│   ├── Models/
│   │
│   └── Services/
│
├── database/
│   ├── migrations/
│   ├── seeders/
│   └── factories/
│
├── resources/
│   └── views/
│
├── routes/
│   └── web.php
│
├── tests/
│
├── public/
├── storage/
├── documentation/
│
├── README.md
├── .env.example
├── .gitignore
└── composer.json
```

## Project Goals

- Reduce manual attendance recording and recordkeeping.
- Simplify the importing and management of cooperative member records.
- Improve the accuracy of attendance information.
- Provide an organized way to monitor member participation.
- Make the system simple and practical for recurring cooperative activities.

## Project Status

Under development.
