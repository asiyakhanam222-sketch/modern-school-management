# Hostel legacy parity
- Admin module: Hostel Rooms, Room Type and Hostel. All legacy form fields retained: room number/name, hostel, room type, beds, cost per bed, description; room type and description; hostel name, Girls/Boys/Combine type, address, intake and description.
- Dynamic options and filters, view/edit/delete, confirmation plus toast, responsive common Tailwind styles, paginated search, print/excel/PDF, typed encrypted references in query parameters. Reused original tables without schema or live school data changes.
- Protect linked master records and rooms with assignment history; prevent capacity/intake reduction below recorded occupancy and movement of assigned rooms. Student Information campus assignment continues to use existing room records.
- Isolated SQLite HostelTest: 52 assertions passed. StudentCvTest rerun: 103 assertions passed. TypeScript, targeted ESLint, production build passed.
- Separate Reports > Student Hostel Details and student/parent hostel catalogue are not included in the admin module. The latter needs explicit access-scope approval before exposing room catalogue data to non-staff.
