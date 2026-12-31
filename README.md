# Sama HR — HR system with fingerprint attendance

A complete HR system written in **plain PHP 8 + MySQL**, with no framework and no Composer.
It runs on XAMPP, shared hosting or any Linux server. The interface is in English and Arabic (RTL), with a light and a dark look: **Dark mode / Light mode** in the menu under your initials (top bar; a sun/moon button on the sign-in page) switches at once and is remembered on that browser; until someone picks one, the device's own light/dark setting decides.

## Features

| Area | What you get |
|---|---|
| **Fingerprint terminals** | ZKTeco and compatible devices connect in one of two ways. **Cloud Server / ADMS (push)**: the terminal sends punches in real time; you can enrol a finger on a terminal from the web page, and fingerprints are copied automatically to every other push terminal. **By IP address (pull, port 4370)**: for terminals without Cloud Server (older TX628, K14, F18…) the server connects to the terminal every few minutes and downloads the punches, and a small bridge script covers branch terminals the server cannot reach. Either way employees are uploaded to terminals automatically, the terminal clock is kept right, and remote commands work: reboot, re-download punches, clear log. **Link terminal numbers** matches the numbers already on a terminal to employees (by name or code), and punches download every 5 minutes by themselves |
| **Phone / laptop fingerprint** | An extra, **off by default**: normally attendance comes from the fingerprint terminals only. When the admin turns it on in **Settings**, employees can also punch with the fingerprint sensor of their own phone or laptop (Touch ID, Windows Hello, Android) using **WebAuthn**. You can restrict punching to the office network |
| **Fingerprint kiosk** | A tablet or laptop at the entrance becomes a punch station. Employees tap and touch the sensor, with no login needed. Part of the phone / laptop fingerprint extra, so it works only while that is on |
| **Home (الرئيسية)** | **Today as a ring**: how many came in, in time or late, who is absent, on leave or not in yet (each line opens those people), and the **total employees**. Under it a small ring per **branch** (opens that branch's employees; *Show as a table* has the numbers) and the **teams working today** with their leader, hours and who came in. Beside it, the **requests waiting for you** with *Approve* and *Reject* on each one, and the **absence streaks** |
| **Daily attendance (الحضور)** | The employees of a day **grouped by team** (core staff by department): each team's line has its leader, how many came in and a small ring. The counts are always for the whole team, also when only the late or the absent are listed. On phones each employee is a block instead of a wide table |
| **Absence streaks (الانقطاع عن العمل)** | Employees absent **3 working days in a row** or more are listed on the home page, longest first, with the first day of the streak and their last attendance. Weekends and holidays don't count, and a day at work, on leave or on a mission ends the streak. The number of days is set in Settings → Attendance and pay rules |
| **Attendance** | Daily report, monthly report (summary plus a day-by-day grid), each employee's calendar and a full punch log. Lateness with a grace period and a table of deductions per shift (a quarter of a day, half a day, a day), early leave, overtime after the shift and on days off, missing check-outs, night shifts, weekends, manual punches. **Adjust the month (تعديل الشهر)**: before payroll is closed, HR or the admin takes absent days, overtime days, or one day's lateness off an employee's month, and the employee sees what was changed and why. Public holidays can exclude departments and teams that work normally that day (a team includes the teams inside it) |
| **Clients (العملاء)** | The banks and companies you place staff at (for example CIB, Banque Misr), each with its own teams and employees. Adding one asks for its **name and type** (bank or company) only. HR chooses every employee's client, team, branch and department on the employee page. Employees with no client are your own staff |
| **Teams (التيمات)** | Teams inside a bank or company, for example CIB **Active** and **Inactive**, each with its own **team leader**. A team can also sit **inside another team** (one level, e.g. **PIL Active** inside **Active**): its own leader approves first; with no leader of its own, or for that leader's own requests, the outer team's leader approves. A head of collection opens **My teams (تيماتي)**: a card for each of their teams with its client, team leader, number of people and who is present, late or absent that day, then one team's people by day or month (with Excel). Two heads side by side each see only their own teams. The outer team's leader sees everyone inside under My team, and filtering by the outer team includes the teams inside it. The team leader approves the team's requests first and sees the team under My team. Each team can also have a **head of collection**, who approves after the team leader and before HR and also sees the team (a team inside a team uses the outer team's head unless it has its own). A team of another client is refused on the employee page. Attendance, employees and payroll filter and export per team |
| **Team hours (مواعيد التيمات)** | Each team can have **its own days and hours**, e.g. one team works Sunday–Thursday 9:00 AM – 5:00 PM plus Friday 10:00 AM – 4:00 PM, another works Sundays only. Everyone in the team follows them instead of their own shift; a team inside a team follows the outer team unless it has its own. **Special days** change a team's hours on one date (or a few): it stays longer or comes in on its day off (the extra time is **overtime**, and nothing is taken off whoever doesn't do it), works other hours, or gets a **day off from the company**, and its people can be told in the bell and by email. The **Team hours** page shows, for any day, which teams work, their hours and who came in (working now, late, absent, not in yet), the teams that are off, and every team's week in one grid. The dashboard lists the teams working today |
| **Branches (الفروع)** | Your offices (for example Cairo, Assiut, Alexandria). Adding a branch asks for its **name only**. Staff of any bank can work in your offices; a bank can also have branches of its own (choose the bank in the filter on the Branches page, then New branch). Each employee and each fingerprint terminal belongs to a branch. Attendance, employees and payroll filter and export per client, team and branch. Departments are shared, so staff in Assiut and Alexandria belong to departments run from Cairo. **Teams and days**: from each branch, open the teams that have people there and see or edit their weekly days and hours and special days (e.g. a team that comes in on Saturday or on a holiday). Counts are for that branch's people; hours apply to the whole team, and a team that also has people in other branches says so |
| **Employees** | Three lists: **All employees**, **Core staff** (موظفين الأقسام: no team — Legal, Accounts, HR, Head Collection, IT…, grouped by department with a count per department) and **Collectors** (المحصّلين: employees in a team and the team leaders, grouped by bank and team with each team's leader and head of collection and a count per team), each with search, filters and Excel. Each list shows **code, name, job title, department (Collectors: branch) and hire date**, then the login and status. Profiles, branches, departments, shifts, team leader, salary and allowances, device PIN, RFID card, **address**, **reference number** (الرقم المرجعي, e.g. an insurance or file number), login accounts. The employee page has tabs for everything: overview, attendance, leaves, permissions, missions, salary history, documents, fingerprints and login. **Left the company**: a button on the employee page asks for the last working day, the reason (resigned, terminated, end of contract, other) and a note; *Back to work* undoes it. From the day after the last working day they are not counted absent and payroll pays only the days worked; their login stops working, their number comes off the terminals (not from a terminal where that number is clearly someone else's), their requests for later days are cancelled, and HR is told which teams or approval steps they were in charge of. They stay in the reports of the months they worked and are listed under *Left the company* on the Employees page (date and reason in the Excel export) |
| **Leaves** | Leave types with yearly balances (paid or unpaid). Each type can open only after N months of service (3 by default for annual and casual leave). Weekends and holidays are excluded automatically, and overlapping or over-balance requests are blocked. **Sick leave needs a photo of the medical report**: the employee picks or takes a photo on the phone (shrunk automatically before upload), and the approvers and HR open it from the request. Any leave type can be set to require an attachment. **The leave year of each employee starts on their hire date**: **15 days in the first year** (annual 8 + casual 7) and **21 from the second** (14 + 7), then **30 days** (23 + 7) from the day an employee completes **10 years** in the company or reaches **age 50**, a new balance on every anniversary and nothing carried over. A leave over the anniversary takes its days from both years. The days are set on the Leave types page (*Days per year*, *Days in the first year of service*, *Days of long service*), and the 10 years and the age of 50 on Settings → Attendance and pay rules (0 = not used). The age comes from the **birth date** on the employee form (or the import file), else from the 14-digit Egyptian national ID; the Leave balances page lists the employees whose age is not known. Employees without a hire date go by the calendar year with 21 days, and the Leave balances page says how many there are. Every balance table starts with the **Total balance** (entitled, used, pending, remaining of both), then annual and casual leave, each with its own days, then the other types (sick and unpaid leave: unlimited), then the absent days. HR sets which types add up to a total, and their days, on the Leave types page (*Part of the total balance of*). Every balance table (Leave balances, the employee's Leaves tab, My leaves and My day) ends with the **absent days of the calendar year**: working days with no punch and no leave, mission or holiday, counted from the first punch the system received (days before you started using it don't count) |
| **Permissions (إذن) and missions (مأمورية)** | A permission is a date plus a from/to time (late arrival, early leave, out during the day). An approved one excuses the lateness or early leave inside its window. Missions are whole days, or a single day between two times, and don't count as absence. **The employee sends a photo of the mission** (JPG, PNG or PDF, shrunk on the phone before upload) with the request; the team leader, the other approvers and HR open it from the request, and nobody else can. HR can save a mission without one, and Settings can switch the photo off. Each employee has **2 hours of permissions a month** and missions have **no limit**; both limits are in Settings → Attendance and pay rules |
| **Approval chain** | **Collectors** (employees in a team): every leave, permission and mission goes **team leader → head of collection → HR** for a team that has a head of collection, otherwise **team leader → administrative manager → HR**. **Core staff** (employees with no team, e.g. Legal, Accounts, HR, Head Collection, IT) and heads of collection go **straight to HR, who decides**: HR's approval is the last. The **CEO** is told (bell) and sees them on the Approvals page under *For your information* (the last 30 days, with what HR decided), but does not approve. Anyone in the chain can reject. The team leader is the one set on the employee, else their bank team's, else their department's. Everyone sees where a request is waiting ("Waiting for: Team leader — Omar Khaled"). Approvers get an inbox with a badge, and HR can decide on behalf of a step that is stuck. A team leader goes straight to their team's head of collection (also when they were not added to the team they lead), and a head of collection's own requests go straight to HR (never through another head). Settings → **Company-wide administrative manager** can be set to **Heads of collection (any of them approves)**: requests of collectors whose team has no head of collection then wait at every head, and whoever acts first decides. On **My day** every employee sees their company, team, team leader and head of collection, the teams they lead or head, and exactly who their requests go to (also shown on the leave, permission and mission forms). |
| **My team** | Team leaders see their team's attendance (today or any day, monthly summary and grid, Excel), each member's calendar, leave balance and open requests, plus a "My team today" card on My day. Administrative managers see the employees of the departments they manage. Nobody can open employees outside their team |
| **Notifications** | Messages inside the system (the bell 🔔 with an unread count). Whoever a request is waiting for (team leader, head of collection, administrative manager, HR) gets a message, and so does the employee when it is approved or rejected. Open pages pick up new messages within 30 seconds and show a pop-up. Employees are also told when their payslip is ready, when they were late or absent the day before, and get a monthly attendance summary. Each of these can go by email too (see below) |
| **Messages and emails to employees (رسائل للموظفين)** | HR writes a message to **one employee, chosen employees, a team, a department, a branch, a client, or everyone**, with an optional attached file (PDF, picture, Word, Excel, PowerPoint). `{name}` is replaced with each employee's name. Employees read it under **My messages** (and the bell), and it is emailed to everyone with an email address. HR sees how many employees it went to, how many by email, and who read it |
| **Complaints and private requests (الشكاوى والطلبات الخاصة)** | From **My complaints and requests** an employee writes a complaint or a private request to HR, and it becomes a chat: HR answers, the employee writes back, and either side is told in the bell. **Only the employee, HR (logins with the *Complaints and private requests* page), the system admin and the CEO can read it.** Team leaders, heads of collection and managers cannot. HR and the admin can answer and close it; the first one who answers handles it from then on; the CEO's messages stand out in the chat. HR closes a conversation when it is done, and the employee writing again reopens it. HR, the admin and the CEO receive complaints, so they have no *My complaints and requests* page of their own |
| **Employee documents** | HR uploads PDF, JPG or PNG papers per employee (ID copy, contract, certificates…) with an optional expiry date. Only HR and admin can see or add them; employees don't have a documents page. Files are stored outside the web root and their content type is checked |
| **Excel** | Import employees and attendance from Excel (.xlsx) or CSV, with English or Arabic column titles |
| **Reports (التقارير)** | One page with 45 reports (absence by day, month, employee, team and in a row; attendance, lateness, missing punches; overtime; requests and balances; payroll; employees; company), each with its filters, on the screen and as **Excel** or **PDF** with the company's logo, in Arabic or English. Every page with data has the same two buttons, each employee has a one-click **full record** (profile, attendance, leaves, permissions, missions, salaries, documents), and the payslips of a month come as one PDF. See [Reports](#reports-التقارير) |
| **Payroll** | Monthly payroll from attendance: absence and lateness deductions, overtime pay (counted in days or in hours, as HR chooses in Settings), unpaid leave, pro-rating for new hires, manual bonus and deductions, Excel export, printable payslips. **Finance approves it**: HR prepares the month and sends it to Finance, Finance approves it or returns it to HR with a note, and employees see their payslips only after approval (can be turned off in Settings). While it waits, the payroll page names who in Finance has to approve it. Employees see their deductions in days of pay (e.g. lateness −0.5), not their pay; HR and Finance see days and amounts |
| **Self-service** | Employees see their day, attendance, leave balance and payslips, and request leave (with the medical report photo for sick leave), permissions and missions |
| **Names and texts (الأسماء والنصوص)** | The **admin** changes any name or sentence written in the system, in Arabic and in English, from Settings: menus, titles, buttons, messages, emails, Excel column titles. See [Names and texts](#names-and-texts-الأسماء-والنصوص) |
| **Users and permissions (المستخدمين والصلاحيات)** | The **admin** chooses which pages every user can open: Employees, Attendance, Leaves/permissions/missions, Payroll, Approve payroll, Fingerprint terminals, Import, Organization, Messages to employees, Complaints and private requests, Settings. Picking a role fills in its usual pages (**HR**: everything except approving payroll; **Finance**: approve payroll; **employee**: self-service only), then the admin can tick or untick any page. Only the admin opens Users and permissions, and only the admin can change a login that opens office pages. **HR picks the role too** when making a login (adding an employee, or on their **Fingerprint & login** tab): from the department, employee, Finance, HR, or CEO while there is none; never admin. The login opens that role's usual pages (an HR login never more than the HR person who made it), and from then on only the admin changes it. Each user sees only their pages in the menu; any other page answers 403. **Pages that come with a department**: on the Departments page the admin can give a department a role and pages (for example Finance → *Approve payroll*, Human Resources → the HR pages). A login made for someone in that department gets them at once, whoever makes it, and moving someone to another department moves their pages with them (to a department with no setting: back to an employee login). Admin logins never change, and nobody but the admin can change their own pages this way |
| **Roles** | **Admin** (everything, gives permissions), **HR**, **Finance** and **employee** as above, **team leader** (per bank team, per department, or set per employee: approves first and sees their team), **head of collection** (per bank team: approves second, instead of the administrative manager), **administrative manager** (per department or one for the company: approves second). Team leaders, heads and managers are normal employee logins; their role comes from where they are assigned; **CEO** (a login with the role **CEO**, made on the employee page → Fingerprint & login or on the Users page, not in Settings; one at a time, so giving the role to someone else makes the CEO before them an employee login. The CEO **sees attendance** (dashboard, daily and monthly reports, punch log, team hours), **leaves, permissions and missions** (everyone's, with their papers, and the leave balances) **and payroll** (every month's payroll, payslips and Excel) without changing anything: no manual punches, no deciding or adding leaves, permissions or missions, no preparing or approving payroll. They also see the requests of core staff and heads of collection and the complaints; HR decides. These are the pages *See attendance*, *See leaves, permissions and missions* and *See payroll* on the Users page, which the admin can also give to anyone else or take away) |

## Requirements

* PHP **8.1+** with `pdo_mysql`, `openssl` and `mbstring` (all are on by default in XAMPP)
* MySQL 5.7+ or MariaDB 10.3+
* Apache with `mod_rewrite`, or Nginx, or PHP's built-in server for testing

## Installation

### Online in one command (Ubuntu or Debian server)

For a company with several branches this is the simplest: the terminals of every branch and every employee's phone reach the server over the internet, and HTTPS (needed for phone fingerprints) comes free from Let's Encrypt.

1. Rent a small Ubuntu 24.04 server (2 GB of memory is plenty for a few hundred employees) and point a domain or subdomain, for example `hr.example.com`, to its IP address.
2. On the server, get the code and run the installer:

```bash
sudo git clone <your repository URL> /var/www/sama
```

```bash
sudo bash /var/www/sama/scripts/install-server.sh --domain=hr.example.com --company="My Company"
```

The installer:

* installs Apache, PHP and MariaDB, and sets the server clock to Cairo (`--timezone=` for another zone)
* makes a database with its own user and writes `config/config.php`
* creates the tables and the admin account; the password is printed once
* gets an HTTPS certificate and sends browsers to `https://`. Fingerprint terminals keep using plain HTTP on `/iclock`, which most terminals need
* backs up the database and the uploaded files every night to `/var/backups/sama` and keeps 14 days
* prints what to type on the terminals

Run it again at any time: it keeps what it made. For example, run it once more after the domain starts pointing to the server, to add HTTPS.

Another company on the same server gets its own copy. Clone into another folder (for example `/var/www/acme`) and run the installer from there with that company's domain. Each folder has its own database, site and backups.

### Option A: XAMPP (Windows)

1. Copy the project folder to `C:\xampp\htdocs\sama`.
2. Copy `config/config.example.php` to `config/config.php`. The defaults (`root`, empty password, database `sama_hr`) match XAMPP.
3. Start Apache and MySQL, then open **http://localhost/sama**.
4. The setup page creates the database and tables and your admin account.

> Fingerprint **terminals** need the app at the web root, because they call `/iclock/...` directly.
> For terminals, add a virtual host or a second port whose DocumentRoot is the `public` folder (see below).

### Option B: Apache or Nginx server

Point the web root to the **`public/`** folder.

```apache
<VirtualHost *:80>
    ServerName hr.example.com
    DocumentRoot /var/www/sama/public
    <Directory /var/www/sama/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

```nginx
server {
    listen 80;
    server_name hr.example.com;
    root /var/www/sama/public;
    index index.php;
    location / { try_files $uri /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

Then either open the site and use the setup page, or run the installer from the command line:

```bash
php database/install.php --admin=admin --password='a-strong-password' --company="My Company"
```

### Option C: quick try with demo data

```bash
cp config/config.example.php config/config.php
```

Edit `config/config.php` with your database credentials, then:

```bash
php database/seed.php
```

```bash
php -S localhost:8000 -t public public/index.php
```

Open http://localhost:8000. Demo logins:

* `admin` / `admin123` (everything; the only one who opens **Users and permissions**)
* `hr` / `hr123456` (HR pages), `rana` / `rana1234` (the admin gave her only Employees and Attendance)
* `omar` / `omar1234` (team leader of Engineering: Ahmed and Dina; head of collection for CIB **Active** and **Inactive**)
* `laila` / `laila123` (team leader of CIB **Active** and manager of the Alexandria office), `youssef` / `youssef123` (team leader of CIB **Inactive** and of Operations)
* `mahmoud` / `mahmoud123` (administrative manager, and the CEO: sees core staff requests that HR decides)
* `ahmed` / `ahmed123` (employee)
* `nour` / `nour1234` (Finance: approves payroll)
* To try registration, open **Create an account** on the sign-in page with employee code `E010` and national ID `28103150110645` (Dina has no login yet)

The seed adds three offices (Cairo head office, Assiut, Alexandria), two banks (CIB with the teams Active and Inactive, Banque Misr with Cards) and a company (Delta Insurance), 12 employees (and one who left the company), 6 weeks of punches, leaves and a payroll for last month approved by Finance.

Configuration can also come from environment variables: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_URL`, `TRUST_PROXY`, `APP_DEBUG`.

## Accounts and registration

The admin account is created once, on the setup page (or with `database/install.php`). Everyone else creates their own account:

1. HR adds the employee (or imports them from Excel) with their **employee code** and **national ID**.
2. The employee opens **Create an account** on the sign-in page, enters the code and national ID, and picks a password. **Their username is their employee code**; the page tells them after signing up.
3. The account is ready right away, with the employee role. HR and admins get a notification in the bell.

**One number for everything: the employee code.** Code `30` signs in with `30` and punches with number `30` on the terminals. Every new login is the employee's code: when HR adds an employee and types only a password, on the **Fingerprint & login** tab, on the admin's **Users** page (pick the employee and leave the username empty) and on the sign-up page. If another login already has that name, the Device PIN is used instead (then code-PIN). HR can still type another username. When an employee's code changes, a login that was the old code becomes the new one (office logins only when the admin changes it). Logins from before this rule keep their names; the admin's **Users** page counts the ones that are another number and changes them to the codes with one button (**Make the username the employee code**; passwords stay).

Team leaders and administrative managers need nothing extra: those come from the department and employee settings. A self-made account always starts as an employee login, whatever the department (the sign-up page is public, so it never hands out office pages). To give it the pages of its department, open the employee's **Fingerprint & login** tab and click **Give this login the pages of its department**, or change their role on the **Users** page.

### Pages that come with a department

On **Organization → Departments**, the admin edits a department and picks **Logins of its staff**: *Not set* (each login is chosen on the Users page, as before), *Employee*, *Finance* or *HR*, then ticks or unticks its pages. From then on:

* a login HR makes for someone in that department (when adding the employee, or later on the **Fingerprint & login** tab) gets that role and those pages straight away; the admin or HR can still pick another role for one person;
* moving an employee to another department moves their login's pages with them; moving to a department with no setting makes it an employee login again;
* *Also give them to the logins of the people already in this department* applies it to everyone already there when you save;
* admin logins never change, and someone who is not the admin cannot change their own pages by moving themselves.

The demo sets Finance → *Approve payroll* and Human Resources → the usual HR pages.

* National IDs are compared on digits only, so spaces and Arabic numerals work.
* After 5 wrong national IDs for one employee code (or 10 failed tries from one address), registration is locked for 15 minutes.
* An employee who already has an account cannot register again; HR resets forgotten passwords from the Users page.
* Registration can be switched off in **Settings → Accounts**. The Users page shows how many employees have no account yet, and how many cannot register because their national ID is missing.

## Fingerprint option 1: ZKTeco terminals (ADMS push)

Works with ZKTeco devices that have **"Cloud Server Setting" / ADMS**. No such menu on your terminal? Use option 1b (by IP address). Examples: K40, K50, MB360, MB460, SpeedFace, ProFace X, uFace, iClock.
Many rebranded devices use the same firmware.

1. On the terminal, open **Menu → Comm. → Cloud Server Setting**:
   * **Server address**: the server's LAN IP or domain (not `localhost`)
   * **Server port**: the web port (80, or the port of your virtual host)
   * **Enable domain name**: ON only if you typed a domain
   * **HTTPS**: OFF unless the server has a valid certificate
   * **Proxy**: OFF
2. Within a minute the terminal appears on **Fingerprint terminals** as *Pending approval*. Click **Approve**.
   All active employees are then uploaded to it, using their **Device PIN** as the user ID.
   You can also add a terminal ahead of time by its serial number.
3. Enrol fingerprints. Either:
   * enrol on the terminal itself as usual, using the same user ID as the employee's Device PIN, or
   * on the employee page, choose **Enrol on terminal**, pick a finger and click **Start enrolment**. The terminal then asks for the finger 3 times.
4. Fingerprint templates uploaded by one terminal are copied to all your other terminals. Employees enrol once and can punch anywhere.

Punches from PINs that don't match an employee are kept as *Unknown PIN*. They are linked automatically when you give an employee that Device PIN.
If a terminal was offline, it uploads its stored punches when it reconnects. Duplicates are ignored.

**No terminal yet?** This simulator speaks the same protocol:

```bash
php scripts/simulate-device.php --url=http://localhost:8000 --sn=SIM0001 --punch=1,2
```

Approve `SIM0001` in the web page and run the command again. Add `--loop` to keep polling for commands. When it receives a remote enrolment, it answers with a fake template.

## Fingerprint option 1b: ZKTeco terminals by IP address (pull, port 4370)

For terminals **without Cloud Server / ADMS**, for example older **TX628**, **K14**, F18, iClock 360. The server talks to the terminal the way the ZKTeco desktop software does: it connects to the terminal's IP address on **port 4370** (TCP, or UDP for older firmware), sends it the queued employee changes and downloads new punches.

1. On the terminal: **Menu → Comm. → Ethernet**: give it a fixed IP address (e.g. `192.168.1.201`).
   **Menu → Comm. → PC Connection**: note the **Comm Key** (0 = none) and the port (4370).
2. On **Fingerprint terminals**, click **Add terminal**, choose **By IP address (pull)**, and enter the IP address, port and Comm Key. The serial number is read from the terminal.
   The server connects right away, reads the list of people on the terminal and today's punches. **Test connection** shows the model, serial number, counts and the terminal's clock.
   * A terminal with **nobody on it** yet gets all active employees (Device PIN = user ID on the terminal).
   * A terminal that **already has people** (enrolled before the system) is left as it is: open **Link terminal numbers** and choose the employee of each number (see below). **Upload all employees** on the terminal's page uploads them anyway; a number that the terminal has under someone else's name is skipped, so nobody there is renamed.
3. **See a punch arrive.** Open the terminal's page (or **Attendance**) and let somebody punch: it shows about a second later. The system stays connected to the terminal, which sends every punch the moment it happens; this does not depend on how many old punches it has. On Windows, `scripts\live-punches.bat` (double-click) shows the same in a window, also while the background task receives them.
4. **The background task** stays connected to the terminals all day without an open page. On Windows (XAMPP) the first page opened after the computer starts, or after an update, starts it by itself (setting *Receive punches from IP terminals by itself*). To have it run from the moment the computer starts, before anybody opens the system, install it once, on the computer that can reach the terminal and the HR database. A browser, Apache and a signed-in desktop are not needed for the worker. The computer must stay awake and the database must be running.
   * **Windows 10/11 with XAMPP**. Right-click `scripts\windows-attendance.bat` and choose **Run as administrator**. This replaces the old **Sama HR - terminals** task, starts it now and at boot under Local Service, and again within a minute if it ever stops. Give that account read access to the application and configuration. For local MySQL, verify that the correct MySQL/MariaDB instance runs as an automatic Windows service. The worker retries if the database starts late. To install the separate five-minute email task too, use `scripts\windows-tasks.bat` instead.
   * **Ubuntu/Debian with systemd**. The server installer includes the service. For an existing install run `sudo bash scripts/install-attendance.sh` from the project. For the default folder check `systemctl status sama-terminals`. The script retires the old project cron entry. Remove any duplicate schedules you added manually.
   * After a code update the task ends by itself and starts again with the new code within a minute (a task installed by an older version: run `windows-attendance.bat` once more). To stop it on Windows, end and disable **Sama HR - terminals** in Task Scheduler. On Linux use `sudo systemctl disable --now sama-terminals` for the default folder.
   * **Verify**. The terminal shows **Live**, and *Background task* on its page says **On**. Close the browser, make a test punch, and reopen the page.
   * One task serves all terminals at the same time: one that is switched off, slow or has a big memory does not hold up the others. It listens first; every 10 seconds it looks whether a punch was missed (made while it was not connected) and only then reads the terminal's memory, from its end back to the last punch it knows or the first one of the day it started, never the old ones before. When that memory cannot be read, live punches go on, and it is tried again a minute later, then every 10 minutes. When a button on a page needs the terminal, the task lets go of it for a moment.
   * Only one runs at a time; a second one ends by itself, and one left over from an older version downloads nothing any more.
   * The web-triggered five-minute download remains a fallback when the worker is absent. The **Attendance only** checkbox keeps employee and clock changes off that terminal. While the task runs, the pages show what it saved.
5. Enrol fingerprints on the terminal itself, with the employee's Device PIN as the user ID.

**UDP timeout on port 4370**. A successful ping only confirms ICMP reachability. A silent UDP connection attempt now gets one TCP fallback on the same configured port. Prefer **Automatic (TCP, then UDP)** to try TCP first. If both fail, check the terminal port, network path and firewall from the computer running the worker and close competing ZKTeco polling software. Avoid exposing port 4370 to the public Internet.

**Terminal in use** means a Sama HR worker holds the database lock for that terminal. A manual attempt waits up to two seconds for the lock. If the terminal is still in use, no second connection starts. Refresh the terminal page to check the last reply and the downloaded punch count. Once the operation finishes, retry the test or download. A requested date range for a re-download is not queued. The scheduled job skips busy terminals. If progress never changes, check for overlapping Task Scheduler, cron or loop jobs and review the running job's output. Keep one scheduled download per installation. Do not clear the terminal log to release a lock.

If it says **wrong Comm Key**, the terminal answered (so the IP address and port are right) but it has a communication password: read it on the terminal (**Menu → Comm. → PC Connection → Comm Key**, on older models **Menu → Options → Comm Opt → COMM Key**), type the same number in **Comm Key** on the terminal's page, click **Save**, then **Test connection**. If it says the terminal **accepted the connection but did not answer**, another program is connected to it right now (ZKTeco software such as ZKTime / ZKBio Time / Attendance Management with real-time monitoring, or another attendance system): ZKTeco terminals talk to one program at a time. Close that program or turn off its automatic connection, then test again (the system retries once by itself and disconnects after each download, so it does not block other programs). If it says the terminal **did not answer**, check the IP address, that the terminal is on the network, and that the server can reach it (see below). To check the network from the server: Windows PowerShell `Test-NetConnection 10.10.10.29 -Port 4370`, Linux `nc -vz 10.10.10.29 4370`.
If it says the terminal **stopped answering while reading punches** (or another step), connecting and the Comm Key worked and the download broke in the middle. The system already waits up to a minute while a terminal with many punches prepares them, and asks once more on a new connection before it gives up. Click **Download punches now** again (saved punches are kept, duplicates are ignored); if it keeps stopping, make sure no ZKTeco program on a PC is connected to the terminal at the same time, and set **Protocol** to the other option (TCP or UDP). Only one download talks to a terminal at a time: a button waits up to 10 seconds for the background task to let go of it, then says "a download from this terminal is still running". A plain **no answer (timeout)** with Protocol set to UDP or TCP only usually means the terminal does not use that protocol: set it to **Automatic (TCP, then UDP)**.

To see exactly what the terminal answers, run the diagnostic on the machine the system runs on; it tries TCP and UDP, reads the terminal's details, users and all its punches, and shows the packets before anything that fails (`--verbose` shows them all). First it says what the system knows about that terminal (connected or not, the last result, whether its page has the same Comm Key) and asks the system's own connection to let go of it meanwhile. It changes nothing on the terminal:

```bash
php scripts/zk-test.php --ip=10.10.10.29 --key=0
```

On Windows (XAMPP), double-click `scripts\zk-test.bat`: it asks for the terminal's IP address and Comm Key, runs the diagnostic and then the system's own download (`pull-devices.php`, so MySQL must be running in XAMPP), and opens the result in Notepad (`zk-test-result.txt` in the system's folder) to copy and send.

What happens on each download: queued commands run (new, changed and left employees; an admin that only exists on the terminal is left alone), the terminal clock is set to the server time when it is more than a minute off (Settings key `device_sync_clock`), and punches newer than the last stored ones are saved (duplicates are ignored). **Re-download punches** reads them again from a date.

**Old punches are left on the terminal.** Attendance starts with the punches of the day the terminal was added (*Punches since* on its page; for terminals from before this version, the day of the update). To get older ones, open **Older punches** on its page, choose the day and click **Re-download punches**; the latest come first, and what does not come at once follows by itself. An address that is on the internet (130.30.30.14) instead of the company's network (10.30.30.14) is pointed out when the terminal does not answer.

**Only new punches are downloaded, the latest first.** A terminal keeps its punches in order and adds new ones at the end, so the server remembers how many it has read (and the last one, to notice a log that was cleared, which is then read again in full, or whose oldest punches were deleted, which carries on after the last one read). A terminal with tens of thousands of punches therefore sends only the few new ones. They are read from the end of its memory, the latest block first, so today's attendance is there within seconds; the ones before follow, newest first, until the first punch of the day that is wanted. Punches are saved block by block as they arrive, so when a download stops half way (a terminal that stalls, a lost connection, the page's time limit) what arrived is kept and the next one carries on from there. A place in the terminal's memory that cannot be read does not hold up the rest.

**The people on the terminal are read before the punches**, once an hour and when their number changes, also with *Attendance only*, so their numbers can be linked while older punches are still coming. Some terminals report 0 people although people punch on them: the list itself is then asked for, and until it comes the system **writes nobody to that terminal** (queued employee changes wait), because writing "the first person" would replace a real one with their fingerprints.

**With a USB drive, without the network:** on the terminal, Menu → USB / PenDrive → Download → *Attendance data*, then *User data*; on the terminal's page, **Copy with a USB drive**, choose `attlog.dat` and `user.dat`. Punches already downloaded are not repeated. **Delete unlinked punches and start from today** clears the punches of that terminal that belong to no employee (people from years ago, wrong numbers) and goes on with today's. **Technical details** on the same page is text to copy for whoever supports the system. Over UDP, when blocks keep arriving with a packet missing, the rest is asked for in smaller blocks (down to 1 KB), which gets through busy or long links. The terminal's status says which problem it is: **Online** (the last download worked), **Answers, download failing** (the address and Comm Key are right, the download stopped: the page shows how many punches were downloaded so far, e.g. 12,285 / 37,412) or **Offline** (it has not answered for 15 minutes). While a terminal takes long to answer, MySQL may close the system's idle database connection (*MySQL server has gone away*): the system opens a new one by itself and carries on. Old 28-byte firmware only accepts numeric PINs and 8-letter names. Copying fingerprint templates between terminals works only on push terminals.

**The server has to reach the terminal's IP.** That is automatic when the server is in the same office network. For branches in other cities, either:
* connect the branches with a **VPN** (most office routers do site-to-site VPN), or
* forward port **4370** on the branch router to the terminal and enter the router's public IP or a dynamic-DNS name (allow only the server's IP if the router can), or
* if the server is online and the branch has no fixed IP: run the **bridge** on any always-on PC in that branch. It reads the terminal over the LAN and forwards everything to the server like a push terminal, so nothing has to be opened on the router. It needs only PHP: copy `scripts/zk-bridge.php` and `app/Services/ZkClient.php` into one folder and run
  ```bash
  php zk-bridge.php --server=https://hr.example.com --device=192.168.1.201 --key=0 --loop=60
  ```
  The terminal then appears on **Fingerprint terminals** as pending: approve it once. On Windows, run it at log-on with Task Scheduler (`php.exe` from XAMPP or the PHP zip, with the `openssl` extension enabled for https).

Example with three branches: **Alexandria K14** — if its menu has *Cloud Server Setting*, use option 1 (push), otherwise add it by IP; **Cairo and Assiut TX628** — add them by IP (or a bridge PC in the branch when the server is online and the branch router cannot be opened). Set each terminal's **branch** on its page.

**No terminal yet?** A fake terminal speaks the same protocol:

```bash
php scripts/fake-zk-device.php --port=4370 --state=fake-zk.json
php scripts/fake-zk-device.php --state=fake-zk.json --punch=1,2
```

Add it by IP `127.0.0.1`. The second command stores punches for PINs 1 and 2; the next download picks them up. The JSON file is the terminal's memory (users, punches, Comm Key, record format).

### Attendance only and live monitoring

For employees enrolled on an IP terminal, tick **Attendance only** on its details page and save. Existing terminals keep their previous mode on upgrade. New IP terminals in the add dialog start with this box checked. The download reads punches without pushing users, executing queued commands, adjusting the clock or downloading fingerprint templates. Review pending commands before disabling this mode, since they can then run again.

A linked Device PIN takes priority. Otherwise a new punch matches an active employee's exact code, including leading zeroes. Unknown IDs remain in the punch log for manual linking. Use consistent IDs across terminals. Check the terminal clock and time zone.

With terminal and attendance permissions, open **Attendance → Daily** for today: a punch shows there about a second after it happens, with the current filters. **Live attendance** chooses the terminal the page listens to when the background task is off (with the task on, all terminals are live). A terminal's own page shows its punches the same way, also those of numbers that are not linked yet. The first punch in the shift window is arrival, the last is departure. A single punch leaves checkout open until the window closes. A day with no punches follows the usual schedule, leave and absence rules. Use **Punch log** for individual events.

## Linking terminal numbers to employees (ربط أرقام البصمة)

Every person on a terminal has a number (user ID / "AC-No"). The employee whose **Device PIN** is that number gets its punches. When the terminal was in use before the system, its numbers are usually not the system's.

**A number that is an employee's code is linked by itself**, on every terminal, with nothing to click: number `30` is the active employee with code `30` (exactly: `030`, `E30` and `30` are three different codes). It happens as soon as the number punches or shows up in a terminal's list of people, and when an employee is added, imported or gets a new code; punches the number made before that count for them too, from their hire date. Whoever can open the terminals gets a notification. The system never decides these alone, they wait under **Needs your check** (each with a button, and **Link them all by code** for the whole list):

* another employee already punches with the number, or the employee already punches with another one;
* the name on a terminal is clearly someone else's, or the number is two different people on two terminals (also when the second terminal's list comes after the number was linked: **Same person** confirms a name that is only written differently; two people need two numbers);
* numbers HR linked or unlinked by hand stay exactly as HR left them (also the links made before this update).

Everything else is on **Fingerprint terminals → Link terminal numbers**:

* One row per number: the **name typed on the terminal**, which terminals have it, its punches in the last 90 days, and the employee who has it now. The list of people is read from IP terminals after a download when it may have changed (at least hourly; **Read names from the terminals** reads it now); push terminals send a person when they are added or changed, and confirm the employees the server sends. Numbers that only appear in punches are listed too.
* Type or pick the employee's **code** (or exact name) next to each number and click **Save links**. **Suggestions** come from the same name (any Arabic spelling, "عبد الله" = "عبدالله", a name cut short by the terminal, initials) or an employee code equal to the number (`E0105` = `105`); **Accept all suggestions** links them all at once.
* **Different name**: the number is linked to an employee, but the terminal has another person's name on it (for example the terminal admin): pick the right employee.
* Saving moves the number's punches to the chosen employee (only from their hire date; earlier ones stay with whoever had them), and from then on its punches count for them. When an employee leaves a number that a terminal has under someone else's name, that terminal's punches with the number stop counting for them. The same number means the same person on every terminal: give each person one number everywhere. Each employee has one number. **Nothing is deleted from the terminals** and fingerprints stay as they are; with *Send new / changed employees to terminals* on, the terminals show the employee's name for the number.
* **Employees not on any terminal**: active employees whose number no terminal has, so they cannot punch there yet.
* **Excel** exports the list. Numbers can also be set in bulk with an Employees import (`Code` + `Device PIN` / `رقم البصمة`).
* A new employee without a Device PIN gets their code when it is a number, otherwise one that is no other employee's code, not on any terminal and in no punch, so it is never another person's number. When an employee's Device PIN changes, the old number is removed from the terminals only if it never punched (otherwise it may be someone else's number there, with their fingerprints).

## Fingerprint option 2: phone, laptop or kiosk (WebAuthn)

**This is an extra, off by default.** Normally the system takes attendance from the fingerprint terminals only (option 1). Only the **admin** turns it on: **Settings → Phone / laptop fingerprint → Also punch with the fingerprint of a phone or laptop** (HR sees the setting but cannot change it). While it is off, *My fingerprint*, the fingerprint button on *My day*, the kiosk and its link, and the enrolment on the employee page are hidden, and the fingerprint and kiosk addresses refuse. Fingerprints registered before stay stored and work again when it is turned back on. When an existing installation is upgraded, it stays on only if phone, laptop or kiosk punches were recorded in the last 30 days.

* An employee opens **My fingerprint → Register fingerprint on this device**, then uses the big fingerprint button on **My day** to check in and out.
* For a **kiosk**, open the kiosk link from **Settings** once on a tablet or laptop with a fingerprint sensor.
  Then, on that same device, open each employee's page as HR and click **Enrol on this device (kiosk)**.
  After that, employees just tap and touch the sensor. If several people are enrolled on the device, the browser shows a list of names to choose from first.
* The fingerprint **never leaves the device**. The device checks it and signs a one-time challenge, and the server checks the signature with the stored public key.
  The server rejects a punch unless the device reports that it verified the user (*user verification required*).
* **HTTPS is required** (plain `http://localhost` also works for testing). Set `APP_URL` in `config/config.php` to the exact public address.
* Limitation: WebAuthn lets the *device* decide how to verify the user. Most phones and laptops use the fingerprint, but some fall back to face unlock or the device PIN.
  If you need strictly fingerprint-only punching, use the terminals (option 1).

With it on, Settings let you turn off personal-device punching (the kiosk keeps working), limit punching to office IP ranges (for example `192.168.1.0/24`), and set the minimum time between two punches.

## How attendance is calculated

Times of day are shown on the 12-hour clock everywhere (`5:05 PM`, `5:05 م` in Arabic), in emails and Excel files too. They are stored as `17:05`, and the time boxes in forms follow the clock format of the computer or phone itself. Lengths of time (`7:30` worked, `0:20` late) are hours and minutes, not a time of day.

* **Whose hours**: a team's special day for that date, else the team's own weekly hours (or those of the team it sits in), else the employee's shift (else the default shift). Days the team or shift doesn't work are days off.
* Each employee day starts **4 hours before that day's start** and ends where the next day's begins, so days with different hours never lose a punch. A night shift such as 10:00 PM – 6:00 AM therefore stays on one day.
* **First punch = check-in, last punch = check-out**, whatever key was pressed on the terminal. Single punches are flagged as *missing check-out*.
* **Late**: arriving after the start of the shift, in whole minutes (9:15:40 is still 9:15). What it costs is the shift's **lateness table**: with the company's policy a quarter of a day until 9:30, half a day until 10:00 and a day after that. Arriving after the start but inside the free time (9:20 when nothing is taken off until 9:30) is recorded as 20 minutes late **without a deduction**: it shows on the day, the reports and the month's late days, and no lateness email is sent for it; Settings can turn this off. Settings can also count every late minute instead (from the shift start, or only the minutes after the grace period). **Early leave**: leaving before the shift ends; more than 15 minutes early without permission is half a day.
* **One punch only** (the check-in or the check-out is missing when the day is over) is half a day. **An absence** without permission or leave is a day, and 3 days from the second one of the same month. Absence is shown on its own everywhere, with its days and the day rate (*2 absent · 4 days × 40.00*); lateness and violations have their own column, and only the payslip adds everything up. All of these are set in Settings.
* **Overtime** is counted the way HR chooses in **Settings → Attendance and pay rules**:
  * **in days**: a day worked on a day off (weekend, or a day the team doesn't work) or a public holiday is **one overtime day**. Staying after the shift on a working day is not overtime. A day off worked for less than a chosen number of hours can count half a day.
  * **in hours** (the default): the time after the end of the shift, and all the hours worked on a day off or a holiday. 8 hours are a day, so 2 hours are a quarter of a day and 4 are half a day.
  * **days and hours**: days off worked are overtime days, and the time after the shift counts in hours.
  * **no overtime**.

  Less than the least time (30 minutes by default, one number for days off and one for after the shift) doesn't count, and the hours of each day are rounded to the nearest hour (2:30 is 3 hours, 2:29 is 2); Settings can round to 15 or 30 minutes, or down. The reports, emails, payslips and HR's changes to a month follow the chosen way.
* **A team's special day** (Team hours → *Special day*) with *The time beyond the team's usual hours is overtime* ticked, as it is from the start:
  * the team usually works 9–5 and is told 9–7: the two hours are overtime. The day itself still ends at 5: leaving at 5 costs nothing and shows *did not stay*.
  * it is told to come on its day off or on a public holiday: everything worked is overtime. Whoever doesn't come isn't absent; the day shows *did not come*.
  * the same length at other times (11–7 instead of 9–5) is not overtime. The overtime rules above (hours or days, the least time, rounding) apply here too.
  * unticked, it is an ordinary working day at those hours, with lateness, early leave and absence: for a day that replaces another working day.
  * *Is off* is a **company day off** (إجازة من الشركة): no absence, no deduction, nothing from the leave balance; whoever comes gets overtime.

  Special days of dates that had passed before this was added keep the way they were counted. A payroll draft made before a special day was added needs *Recalculate*.
* With no punches, a day is a weekend, a company day off, holiday, leave, mission or absence.
* An approved **permission** (or a mission with times) cancels the lateness or early leave that falls inside its time window. A whole-day mission or an approved leave excuses the whole day, and a permission or mission that reaches the start or the end of the day explains the missing punch.
* A public holiday can list departments and teams that work normally (for example a bank team that comes in). For them, and for the teams inside a listed team, the day is an ordinary working day. A team's special working day on a holiday does the same when its time is not overtime.
* Leave requests count the employee's working days the same way (team hours, special days, holidays). Payroll's minute rate uses the team's average day.
* **HR's changes to a month (تعديل الشهر)**: on an employee's month (Attendance → the employee, or the employee page → Attendance), whoever has the page *Attendance* (HR and the admin) can take off:
  * **off the month**: absent days and overtime (days, or hours like `1:30`, as Settings count it), each number on its own; days are whole or half. There is no fixed rate between them: for someone absent 5 days who also worked 3 days off, HR may take 2 absent days and 2 overtime days off, or only the absent days.
  * **one day**: *Adjust* on the day changes its deduction: none, a quarter of a day, half a day, a day… An absence with *No deduction* is no longer an absence, and *One day* is an absence HR agreed to (it does not count as repeated). When lateness is counted by the minute, HR takes minutes off instead.
  * **a violation**: *Record a violation* adds a deduction to a day, for example tampering with the attendance (a day).

  A reason is required. The punches stay as they are; the monthly reports, the absent days next to the leave balances and the payroll count what is left, and show what was taken off, for example `3 (5 − 2)`. A draft payslip is worked out again at once. The employee gets a notification and sees each change with its reason, who made it and when, on My attendance and on the payslip. A change can be cancelled; it stays in the list as cancelled. Once the month's payroll is with Finance or approved nothing can be changed (HR can take it back from Finance). HR staff cannot adjust their own month; someone else in HR or the admin does. The CEO, Finance and team leaders only see the changes.
* **Absence streak (انقطاع)**: absent on N working days in a row (3 by default, Settings → Attendance and pay rules). Weekends, holidays and today before the shift ends are skipped; a day with punches, a leave or a mission ends it. Streaks are looked up as far as 90 days back.

### Attendance and pay rules (قواعد الحضور والمرتبات)

**Settings → Attendance and pay rules** (its own line in the menu too) has everything HR needs for these calculations on one page. Whoever has the page *Settings* (the admin and HR) can change it:

* **Working hours and lateness**: each shift is a card with its hours, days off and lateness table, written in times of arrival (no deduction until 9:15, a quarter of a day until 9:30, half a day until 10:00, later a day). *Edit* changes the times, the deductions and the number of steps; moving the start moves the times with it. *Put a department on this shift* moves everyone of a department or a team at once.
* **Violations and their deductions**: one punch only, leaving early without permission, an absence, a repeated absence (from which one of the month) and tampering, each picked in days of pay. *More options* has lateness by the minute and the days of an absence streak.
* **Overtime**: in hours, in days, both or none; how many hours make a day (8); rounding; and under *More options* what an overtime hour or day is paid and the least time.
* **Pay**: the day divisor (30), whether the allowances count in a day's pay, Finance's approval, and an example (salary, allowances, days absent, overtime days) that works out the net pay while you type.
* **Permissions and missions**: permissions a month (2), the longest one (2 hours) and their hours a month (4), hours of missions a month (0 = no limit; a whole-day mission counts the hours of the shift), and whether a mission needs a photo. Unused permissions are not carried over.
* **Default shift**, for employees without one, with links to the team hours, public holidays and leave types.

When a rule that changes the pay is saved, every **draft** payroll is worked out again (bonuses and other deductions stay). A payroll that is with Finance or approved keeps its numbers. Attendance reports always use the rules as they are now, also for past months.

## Approval chain

Two kinds of employees:

* **Collectors** (employees in a team, and team leaders): team leader → head of collection → HR, as below.
* **Core staff** (no team: Legal, Accounts, HR, Head Collection, IT…) and **heads of collection**: straight to **HR**, who decides (the last step). The **CEO** is only told: a bell notification for each new request, and the requests of the last 30 days on the Approvals page with what HR decided. To make the CEO, give their login the role **CEO** (employee page → Fingerprint & login, or the Users page); Settings → Approval chain shows who it is. A team leader set on a core staff member themself still approves first.
* Upgrading from a version where the CEO approved after HR: a request waiting at the CEO is approved when HR had already approved it; otherwise HR decides it.

Someone who left the company is skipped as an approver until a new one is chosen; requests already waiting at them can be decided by HR on the Approvals page.

Set it up once:

1. On each department, choose its **Team leader** (Organization → Departments). For staff placed at a bank, choose each bank team's leader instead (Organization → Teams, e.g. CIB "Active"). To give one employee a different team leader, set it on that employee.
2. On each bank team, choose its **Head of collection** (Organization → Teams). A team inside a team uses the outer team's head unless it has its own.
3. On each department, choose an **Administrative manager**, or set a company-wide one in **Settings → Approval chain**. It approves for collectors whose team has no head of collection.
4. Give team leaders, heads and managers a **login** (Employee page → Fingerprint & login), so they can approve.
5. Tick **This is the Collection department** on that department (Organization → Departments; a department called Collection, كوليكشن or تحصيل is ticked by itself, "Head Collection" is not). The Departments page then shows each head of collection with their teams, team leaders and head counts, the teams that have no head, and the people of the department who are in no team: the system takes someone without a team for core staff, so their requests would go straight to HR. HR also sees that list on the Collectors page, and is told when saving such an employee.

When a collector sends a leave, permission or mission, it goes to their team leader first, then the head of collection of their team (or, without one, the administrative manager), then HR.
Requests sent before a head of collection was chosen keep the steps they started with.
A step is skipped when nobody is set, when the approver is the requester, or when the step is turned off in Settings.
A rejection at any step ends the request. Each request shows a row of steps (✓ approved, ⏳ waiting, ✗ rejected) with names, times and notes.
HR can also enter a request as already approved.

## Notifications

Every user has a bell 🔔 in the top bar:
* **Team leader / administrative manager**: a message when a request reaches their step, linking to **Approvals**.
* **HR and admins**: a message when a request reaches the HR step.
* **Employee**: a message when their request is approved or rejected (with the approver's note).
* **Complaints and private requests**: HR, the admin and the CEO hear of a new one; after that, the employee's messages go to the person handling it, and the answers go to the employee.

Messages are shown in the reader's language. Approvers need a **login** linked to their employee record (Employee page → Fingerprint & login).

### Email

**Settings → Email notifications**: fill in the SMTP server and click **Send test**, then turn on **Send emails**.

* Gmail: `smtp.gmail.com`, port 587, STARTTLS, the Gmail address as user name and an **App Password** (Google account → Security → 2-Step Verification → App passwords), not the normal password. A normal Gmail account sends about 500 emails a day; Google Workspace about 2,000.
* Microsoft 365: `smtp.office365.com`, port 587, STARTTLS.

With **Send emails** on, open **Settings → Emails: when and to whom**. Every kind of email has a row where HR chooses:

* **How it goes out**: *Automatically*, *After HR approves it*, or *Don't send*.
* **When**: a time of day, or empty for as soon as it happens. A payslip email at 4:00 PM waits until 4:00 PM (tomorrow if 4:00 PM has passed). Lateness, absence and the monthly summary are worked out and sent at their time (default 8:00 AM), each at its own.
* **To whom**: the employee, their team leader (one list with their team), and HR (one list with everyone, sent to the HR notification emails).

| Email | What it says | Can go to |
|---|---|---|
| Payslip ready | days worked and days deducted, like the payslip in the system; no amounts. HR's list has everyone's days | employee, HR |
| Absence | absent the day before (no punch and no leave or mission) | employee, team leader, HR |
| Lateness | late the day before: shift start, check-in, minutes late | employee, team leader, HR |
| Monthly attendance | on the 1st (until the 3rd if nobody opened the system): present, late, absent, leave, missions, worked hours for last month | employee, team leader, HR |
| Request decided | their leave, permission or mission was approved or rejected | employee |
| Team hours changed | their team works or is off on a special day | employee |
| Request waiting for approval | a request reached its approver (team leader, head of collection, manager, HR); never waits for HR | the approver |
| Messages to employees | always, when HR writes one (see Features) | the people HR picks |

**After HR approves it**: the emails wait on the same page under *Emails waiting for your approval*, grouped by type and day, and everyone with the Settings page gets a notice in the bell. HR opens the list, can look at each email, unticks anyone who should not get it, and clicks **Send the ticked** (they go out at the type's time, or right away) or **Don't send the ticked**. The *Sent emails* log on the Email notifications tab shows waiting, scheduled and dropped emails too. Upgrading keeps what was switched off before.

Employees see every one of these in the system too (the bell, My messages), so employees without an email address miss nothing. The settings page lists them so HR can add their emails.

Emails are queued and sent right after the page that created them finishes loading (messages to many employees: for up to a minute), so it works on XAMPP with nothing else to set up. To send the rest, retry failures and send emails at their time even when nobody opens the system, run `php scripts/send-emails.php` every 5 minutes:

* Linux: the one-command installer adds the cron job. By hand: `*/5 * * * * www-data php /var/www/sama/scripts/send-emails.php`
* Windows (XAMPP): Task Scheduler → Create Basic Task → Daily → Start a program: `C:\xampp\php\php.exe`, arguments `C:\xampp\htdocs\sama\scripts\send-emails.php`; then in the task's Triggers tab, repeat every 5 minutes for 1 day.

## Excel import

Go to **Import from Excel** and download a template. Column titles can be in English or Arabic, in any order:

* **Employees**: `Code` (الكود), `Name` (الاسم), `Team` (التيم), `Branch` (الفرع), `Department` (القسم), `Job title`, `Hire date`, `Base salary`, `Allowances`, `Phone`, `Email`, `National ID`, `Reference number` (الرقم المرجعي), `Address` (العنوان), `Device PIN` (رقم البصمة), `Shift`, `Team leader code`, `Status`.
  Optional `Client` (العميل; `Company`, `Bank` and `البنك` also work) column: teams and the bank's own branches are looked up inside that client, and missing clients and teams are created. A branch name that is one of your offices is used for staff of any company. The column is needed when two companies have a team or branch with the same name.
  Rows are matched by code (existing employees are updated), and missing branches and departments are created. Company, team, branch and department names are matched whatever the capitals, extra spaces or Arabic letter forms ("CIB" in the sheet finds the bank saved as "cib"), so no duplicates are made.
* **Attendance**: `Code` or `Device PIN`, plus either `Date` + `Check in` / `Check out`, `Date` + `Time` (one row per punch), or one date-time column.
  Punches that already exist are skipped.

Dates can be `YYYY-MM-DD` or `DD/MM/YYYY`, or real Excel date cells. Arabic digits and `AM/PM` or `ص/م` times are understood.
Old `.xls` files must be saved as `.xlsx` (or CSV) first. Excel files are read and written with PHP's `zip` extension when it is on, and with the app's own code when it is off (XAMPP ships with `extension=zip` commented out in `php.ini`), so nothing has to be changed in `php.ini`.

## The menu

The menu is a narrow black bar with a few sections; the pages of the open section are tabs on top of the page (on a computer, pointing at a section lists them too). Each user sees only the pages they were given:

| Section | Pages |
|---|---|
| **Home** | today, branches, teams, requests waiting for you, absence streaks |
| **Employees** | All employees, Core staff, Collectors, Messages to employees, Import from Excel |
| **Attendance** | Daily, Monthly, Punch log, Team hours, Fingerprint terminals |
| **Requests** | Approvals, Leaves, Leave balances, Permissions, Missions |
| **Payroll** | Payroll |
| **Reports** | All reports |
| **Complaints** | Complaints and requests |
| **Company** | Clients, Teams, Branches, Departments, Shifts, Public holidays, Leave types |
| **Settings** | General, Attendance and pay rules, Email notifications, Emails: when and to whom, Names and texts (admin only), Users and permissions (admin only) |

Someone in HR who is also an employee has **My page** (their own day, attendance, requests and payslips), and whoever leads a team has **My team**. An employee opens on **My day**: a ring with the hours worked so far, the buttons to ask for a leave, a permission or a mission, the requests still waiting and the balances. On phones the first four sections are at the bottom of the screen and **More** has the rest. The search box on top finds an employee by name or code from any page. The language, dark mode and signing out are under your initials.

The sections are in `app/Services/Nav.php`.

## Reports (التقارير)

**Reports** in the menu lists every report by topic: absence, attendance, overtime, requests, payroll, employees, company. A report opens on the screen with its filters (period with quick choices, month or year, department, client, team, branch, employee, status) and has two buttons, **Excel** and **PDF**. The same buttons are on every page that shows data: attendance, my team, team hours, requests, balances, employees, payroll, payslips, terminals, clients, teams, branches…, and on the employee's own pages.

* **One look.** Every file starts with the company's logo and name, the report's name, its period and filters, and who made it and when. It is in the language the user has open. The Excel file has all the columns, with the column names on row 6 (frozen, with filters) so it can be sorted at once; the PDF leaves out the less used ones so it fits an A4 page, repeats the column names on every page and numbers the pages.
* **Who sees what.** The reports follow the pages a user was given: payroll only with a payroll page, attendance with an attendance page, and so on. A **team leader** or **head of collection** has the absence, attendance, overtime and request reports of their own people only. An **employee** downloads only their own month, requests and payslips, and their payslip shows days, not money.
* **Totals follow the filter.** In Excel the last line adds up the rows on the screen: choose a branch in a column's filter and it shows the total of that branch.
* **Payslips.** *All payslips (PDF)* on a month's payroll gives one file with a page for each employee, to print and hand out.
* **Long periods.** Day-by-day attendance and the punch log take up to 93 days at a time, the others a year. The page says so when it cuts a longer period.
* **Nothing to install.** The PDF is written by the system itself (`app/Services/Pdf.php`, with the Arabic letters joined and right to left), so it works on XAMPP as it is, without the `gd` or `zip` extensions. The font is Alexandria (SIL Open Font License, `app/fonts/OFL.txt`).

The logo is `public/assets/img/logo.png`. The reports are in `app/Services/ReportData.php` (what is in them) and `app/Services/Reports.php` (their names, filters and who may open them).

## Names and texts (الأسماء والنصوص)

**Settings → Names and texts**, for the admin only (HR gets no menu entry and a 403).

- **Main names**: every menu entry and the names used most (Permission, Mission, Team leader…), in Arabic and in English. Write the new name and click Save: everyone sees it on the next page they open.
- **Any other text**: search for a word or a sentence as it is written on the page. The spelling of the Arabic letters does not matter (اذن finds إذن).
- **A word everywhere**: after a name changes, the page says in how many other texts the old one is written. *Change them too* (or *Change "…" everywhere to*) lists what each text would become; correct any of them, then Save. Nothing is saved before that.
- `:n`, `:name` … in a text are filled in by the system (a number, a name), so a text cannot be saved without them.
- **Changed** lists what is not the original; *Bring it back*, or an empty box, restores the original.

Names of your own things are not here but on their pages: company name (Settings → General), departments, branches, teams, leave types, shifts. The changes are kept in the table `custom_texts`, so they are part of a database backup and an update of the system does not touch them. An Excel file exported with new column titles can still be imported.

## Backup (النسخ الاحتياطي)

**Settings → Backup** (the admin only). It works on Windows with nothing to install: no `mysqldump`, no Task Scheduler.

* **Every day by itself.** The first page anyone opens after the time you choose (2:00 at first) starts it in the background. If the computer was off, it is made when somebody opens the system again. A failure is tried again after an hour, and the admins see it in the bell and as a number on the menu.
* **What is copied.** The whole database in one compressed file a day, and the uploaded files (employees' papers, medical reports, mission photos, messages) in `files`, each copied once. Files deleted from the system stay in the backup. Every copy is read back and checked before it counts.
* **Where.** `C:\sama-backup\hr` at first (the last part is the system's folder name), which survives when XAMPP is removed. Choose a **second place outside the computer** too: an external drive, a shared folder on another computer, or the Google Drive folder. If Apache runs as a Windows service, it does not see drives connected for your user: write a shared folder as `\\SERVER\folder`, and let the service sign in as a user who may write there.
* **How long.** 30 days (change it on the page). The latest five are never deleted.
* **Restore** on the page asks for the admin's password. It first keeps a copy of what is there now, and puts that back by itself if anything fails. Pages wait for a minute or two meanwhile. Emails that were waiting in the copy go to HR (**Emails: when and to whom**) instead of being sent twice, and IP terminals send the punches that came after the copy again.
* **On a new computer:** install XAMPP and the system, start MySQL, then double-click `scripts\restore-backup.bat` and give it the backup's folder.

A copy holds salaries, national IDs, employees' papers and the password of the mail server: keep it private. `config/config.php` is not in it.

```
C:\sama-backup\hr
  database\sama-2026-12-30-020000.sql.gz    phpMyAdmin can import it too
  files\documents\…
```

On Linux the folder is `storage/backups` until you choose another one. A server set up with `install-server.sh` also has its own nightly copy in `/var/backups`.

## Logo and colours

The Sama Alwasl logo is in `public/assets/img/`:

* `logo.png` for light backgrounds (login page, payslips)
* `logo-light.png` with light lettering, for dark backgrounds (kiosk, dark mode)
* `mark-light.png`, the coins and the S alone, for the black bar
* `favicon.png` and `apple-touch-icon.png` for the browser tab and phone home screen

To use another logo, replace these files and keep the same names. The colours are taken from the logo: coin gold `#F0C010`, ring gold `#D5C46C` and black. They are CSS variables at the top of `public/assets/css/app.css` (`--primary`, `--ring`, `--frame`).

The typeface is **Alexandria** (Arabic and Latin), in `public/assets/fonts/` with its licence (SIL Open Font License, free to use and to ship). It is served by the system itself, so it works in an office without internet.

## Upgrading

Copy the new files over the old ones (on a server set up with the installer: `cd /var/www/sama && sudo git pull`). The database is upgraded automatically on the next page load (new tables and columns are added, and existing data is kept).

Schema version 39 counts leave by each employee's own year, from the hire date: used and remaining days are worked out again from the leave requests, so check the hire dates first. A request over two leave years saves the working days charged to each; older ones use the available shift and holiday calendar. Review those balances if schedules have changed. A request still has one approval workflow.

When importing attendance, a row with both Code and Device PIN must match the same employee. For paired Check in and Check out columns, a checkout earlier than the check-in belongs to the next day. Use separate timestamped rows for other cases.

**Existing Linux installations** need a one-time update to the nightly cron job. Pulling the code alone leaves the old job in place. For the default site, install the backup script and verify one backup first. Substitute your actual site paths and database name for custom installations.

```bash
sudo install -m 700 -o root -g root /var/www/sama/scripts/backup.sh /usr/local/sbin/sama-backup
sudo /usr/local/sbin/sama-backup /var/www/sama /var/backups/sama /etc/sama-backup.cnf sama_hr
```

After a successful backup, replace the old backup line in `/etc/cron.d/sama-backup` with the following line.

```cron
30 2 * * * root /usr/local/sbin/sama-backup /var/www/sama /var/backups/sama /etc/sama-backup.cnf sama_hr
```

## Payroll formulas

```
daily rate   = (base salary + allowances) ÷ day divisor (30)
minute rate  = daily rate ÷ the hours in a day's pay (8; 0 = the hours of the shift)
gross        = base (pro-rated for new hires) + allowances + overtime + bonus
overtime     = minutes on days off × minute rate × rate (1) + minutes after the shift × minute rate × rate (1)
               or, counted in days: overtime days × daily rate × rate (1)
deductions   = days of pay for absence (1 for the first of the month, 3 for the next ones) × daily rate
             + days of pay for lateness, early leave, missing punches and violations × daily rate
               (or, lateness by the minute: late and early-leave minutes × minute rate × their rates)
             + unpaid-leave days × daily rate
             + other deductions (loans, insurance, tax… entered manually)
net          = gross − deductions, never below zero
```

Example: a salary of 1000 and allowances of 200 make a day 40. Five absences HR agreed to (200) and three overtime days (120) give 1200 − 200 + 120 = 1120.

Absent days, overtime and lateness are what is left after HR's changes to the month (see *How attendance is calculated*).

All these numbers can be changed in **Settings → Attendance and pay rules**. Recalculating a draft payroll keeps your manual bonuses and deductions.

**One payroll, every branch.** The month is worked out and closed once for all branches. The payroll page has a tile for each branch (net pay and number of employees): click it to see its people, and the title, the total and the name of the downloaded file say which branch it is. *Send to Finance* and *Finalize* are always for the whole month, whatever is filtered. The sheet lists one branch after the other with the branch next to the name, in Excel and PDF, and **Reports → Payroll by branch** has the totals side by side. Employees without a branch are listed last, and HR is told to choose their branch before closing the month. While the month is a draft it follows the branch on the employee page; from the moment it is sent to Finance (or finalized) each payslip keeps its branch, so an old month does not change when somebody moves or a branch is deleted. Months closed before this was added took the branch each employee was in on the day of the upgrade.

Approval: **HR** runs the month (draft), adjusts bonuses and deductions, and clicks **Send to Finance**. While Finance reviews it the payroll is locked, and HR can **Take back** to change it. **Finance** (users given the page *Approve payroll* on the Users page; the Finance role has it) gets a notification and a badge, then clicks **Approve payroll** or **Return to HR** with a note. After approval the payroll is locked and employees can see their payslips. If there is no Finance user, an admin approves. Turn off *Finance approves the payroll* in **Settings → Attendance and pay rules** to let HR finalize directly.

## Size and speed

Load-tested with **2,012 employees** (each with a login), **500,000 fingerprint punches** (six months), 300 requests waiting for approval, on a 4-core server:

| | Result |
|---|---|
| Every page | answers in under 0.15 s (dashboard 0.15 s, monthly attendance 0.04 s, employee self-service 0.01–0.02 s). On the rare day when nobody has punched for a week (for example the terminals were unplugged) the dashboard takes about 1.2 s, because every employee's absence streak is then looked up 90 days back |
| 200 users clicking non-stop at the same moment | about 280 pages per second, no errors, 0.7 s per page. A real user clicks every 10–30 seconds, so that is a few thousand people working at once |
| Payroll for 2,012 employees | under 1 second, 18 MB of memory |
| Long lists (employees, attendance, users, requests, payslips) | 100 rows per page; a page opens in under half a second on an ordinary office PC. Excel and PDF files always contain everyone |
| Reports for 300 employees | most files are ready in under half a second; a whole month day by day (9,000 lines, 334 pages as PDF) takes about 1.5 s |

**300 people at the same time.** Tried with 300 employees, each with their own login and a browser's connections, together with HR, an admin, team leaders approving and punches arriving from three terminals; a year of punches (146,000) in the database; Apache and MySQL set up as in XAMPP (150 connections, 151 database connections, 16M, no OPcache) on a Linux computer with 4 cores and 16 GB, on its own network:

| | |
|---|---|
| Everyone signs in in the same second | the last one is in after about 10 seconds; checking 300 passwords is what takes the time |
| 40 seconds of normal use after that (a page every 2–6 seconds each) | most pages in 0.02–0.05 s, no errors |
| All 300 open *My day* in the same second | everyone has it in under 3 s |
| All 300 send a leave in the same second, clicking twice | 300 saved, the 300 second clicks refused, none lost |

Two things made this work: `public/.htaccess` closes a connection as soon as its page has arrived (Apache keeps it for 5 more seconds otherwise, and 300 browsers fill its 150 places: pages waited up to 23 s and some styles never came), and a page that finds every MySQL connection taken waits for one instead of showing an error.

For a large company: in XAMPP's `my.ini` raise `innodb_buffer_pool_size` (XAMPP ships with 16M) to `512M`–`1G`, and keep PHP's `memory_limit` at `256M` or more.

## Tests

The test suite needs no Composer. It wipes and uses a separate database whose name must contain `test`:

```bash
mysql -u root -e "CREATE DATABASE sama_hr_test"
```

```bash
DB_NAME=sama_hr_test php tests/run.php
```

It covers CBOR and WebAuthn verification, using a software authenticator for ES256 and RS256 plus attack cases (wrong challenge, wrong origin, wrong RP ID, missing user verification, forged signature, cloned authenticator).
It also covers the reports (every one in both languages, the same numbers as the pages, Arabic text in the PDF, and who may see what), one payroll for every branch (totals per branch, the Excel total that follows the filter, a closed month that keeps its branches), every attendance rule, absence streaks and the home page's employees per branch, the menu of each role and which page is open, deciding a request from the home page, daily attendance grouped by team, leave balances, the leave year from the hire date with 15 days in the first year, 21 later and 30 after 10 years or over age 50, the date of birth read from the national ID, and the 3-month waiting period, holidays per department and per team, the approval chain (collectors; core staff and heads of collection decided by HR while the CEO is told and sees them; the CEO made from the login role, one at a time, seeing attendance, leaves, permissions, missions and payroll without changing them; old CEO steps moved to HR on upgrade), two heads of collection who each see only their own teams, the Collection department and its people without a team, employees who left the company (last working day, payroll, login, terminals, back to work), each branch's teams and days, permissions and missions, the employee lists' columns, address and reference number (form, employee page, import), clients, teams and branches (placing employees, team leaders approving first, filters, import), per-user permissions (role defaults, pages chosen by the admin, 403 on other pages, no takeover of admin logins, pages that come with a department and move with the employee), Finance approval of payroll, sick-leave photos and mission photos (required from the employee, optional for HR, who may open them, fake files refused), Excel reading/writing and imports, document uploads (HR only), email notifications (each type automatic, after HR approval or off, at its time, to the employee, team leader lists and HR lists; with a fake SMTP server: AUTH PLAIN/LOGIN, dot-stuffing, refused recipients, unreachable server), payroll arithmetic (overtime in days: days off and holidays worked, not time after the shift), HR's changes to a month (absent and overtime days each on their own, half days, one day's lateness or absence, never more than there is, reason required, not one's own month, draft payslip follows, cancelled, locked with the payroll, who may change and who only sees), the ZKTeco push protocol over HTTP, the ZKTeco port 4370 protocol against a fake terminal (TCP and UDP, every record format, Comm Key, old firmware, uploading users, downloading punches once, clock fix, unreachable terminal, the bridge script), the list of people on terminals, linking terminal numbers to employees (suggestions, moving punches, never renaming or deleting someone else on a terminal), free numbers for new employees and the automatic download, usernames from fingerprint numbers (new employee, Access tab, Users page, sign-up), complaints and private requests (only the employee, HR, the admin and the CEO can read or write; not team leaders or other employees; HR and the CEO cannot send one; who is told, closing and reopening), absent days next to the leave balances, the total balance (annual 14 + casual 7 = 21, shown first, each type stopping at its own days, 21 + 6 split into 14 + 7 once on upgrade, HR's choices kept), and login/CSRF protection.

## Security notes

* Change the admin password after installing, and serve the site over HTTPS.
* Only **approved** terminals can upload punches. Disable auto-registration in Settings if you prefer to add terminals by serial number only.
* All forms are protected against CSRF, passwords use `password_hash`, and logins are rate-limited (5 failures per 15 minutes).
* Fingerprint **templates** uploaded by terminals are stored in the database so they can be copied to your other terminals.
  They are biometric data: restrict database access and backups accordingly, or turn off "Copy fingerprints…" in Settings.
* Browser fingerprints store only a public key. No biometric data reaches the server.

## Project structure

```
app/
  Core/          App, DB (PDO), Router, Auth, Settings, Lang
  Controllers/   one controller per area (+ IclockController for terminals)
  Services/      AttendanceEngine, PayrollService, LeaveService, RequestService, Workflow, DeviceService,
                 ZkClient (ZKTeco port 4370 protocol), DevicePull, PinLink (terminal numbers ↔ employees),
                 WebAuthn, Cbor, Xlsx, Importer, DocumentService, Mailer, SmtpClient, Notifier,
                 Installer (incl. migrations)
  helpers.php    view/url/csrf/date helpers
  routes.php
views/           PHP templates
lang/ar.php      Arabic translation
public/          web root: index.php, assets, .htaccess
database/        schema.sql, install.php, seed.php
scripts/         install-server.sh (puts a copy online on Ubuntu/Debian), simulate-device.php (ZKTeco push simulator),
                 pull-devices.php (reads IP terminals; --loop=10 stays connected and saves punches as they happen), zk-bridge.php (branch PC bridge),
                 zk-test.php (connection diagnostic for an IP terminal),
                 fake-zk-device.php (fake IP terminal), send-emails.php (email queue worker),
                 windows-attendance.bat (attendance at boot), windows-tasks.bat (also schedules emails), install-attendance.sh (systemd)
storage/         uploaded employee documents and leave attachments (not web-accessible)
tests/           run.php (test suite)
```
