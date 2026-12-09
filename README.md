# Wallet Module (Laravel Assignment — Task 1)

A concurrency-safe Laravel wallet API focused on financial correctness: no negative balances, no A↔B deadlocks, retry-safe idempotency, double-entry ledger accounting, and a parallel 5,000-transfer verification command.

---

## Quick Start

### Prerequisites
- PHP 8.3+
- Composer
- MySQL 8+ (InnoDB)

### Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Configure MySQL in `.env`:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=task_1_wallet
DB_USERNAME=root
DB_PASSWORD=
```

Create the database, run migrations + demo seeder, and start the API server:

```bash
php artisan migrate --seed
php artisan serve
```

The seeder creates 3 demo users (password for all: `password`):
- `alice@example.com` (balance: `1000.00`)
- `bob@example.com` (balance: `1000.00`)
- `charlie@example.com` (balance: `500.00`)

---

## API Endpoints

Auth uses stateless **HTTP Basic Auth** (`email` + `password`).
All `POST` money endpoints require an `Idempotency-Key` header so slow-network retries never double-charge.

### 1. Register a User
```bash
curl -X POST http://127.0.0.1:8000/api/register \
  -H "Content-Type: application/json" \
  -d '{"name":"Dave","email":"dave@example.com","password":"password"}'
```

### 2. Check Wallet Balance
```bash
curl -u alice@example.com:password http://127.0.0.1:8000/api/wallet
```

### 3. Deposit Money
```bash
curl -X POST http://127.0.0.1:8000/api/wallet/deposit \
  -u alice@example.com:password \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: dep-2026-001" \
  -d '{"amount":"250.50","description":"Salary top-up"}'
```

### 4. Transfer Money
```bash
curl -X POST http://127.0.0.1:8000/api/wallet/transfer \
  -u alice@example.com:password \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: trf-2026-001" \
  -d '{"to_user_id":2,"amount":"100.00","description":"Lunch split"}'
```
Sending the exact same request again with `Idempotency-Key: trf-2026-001` returns the original `201` response with header `Idempotency-Replayed: true` without touching balances. Reusing the same key with a different amount or recipient returns `409 Conflict`.

### 5. Paginated Ledger History
```bash
curl -u alice@example.com:password "http://127.0.0.1:8000/api/wallet/history?per_page=10&entry_type=debit"
```
Query parameters:
- `per_page` (`1`–`100`, default `15`)
- `entry_type` (optional: `credit` or `debit`)

---

## Running the 5,000-Transfer Parallel Stress Test

```bash
php artisan wallet:stress-test
```

Optional flags (handy for quick runs during demos):
```bash
php artisan wallet:stress-test --transfers=5000 --workers=20 --users=10 --initial-balance=10000
```

What it tests simultaneously across 20 parallel PHP worker processes:
1. **Opposite-direction deadlock storm:** Even workers hammer `User 0 -> User 1` while odd workers simultaneously hammer `User 1 -> User 0`.
2. **Overspend / negative balance guard:** A low-balance user (`50.00`) is hammered concurrently with `10.00` transfers.
3. **Retry idempotency:** Workers periodically replay identical `Idempotency-Key` transfers.
4. **Random peer transfers** across all test users.

After all workers finish, the command audits MySQL directly and verifies:
- Total money conserved (`initial deposits == sum of all user wallets + collected fees`)
- Zero negative balances
- Every wallet's `balance` equals `SUM(credit) - SUM(debit)` in `ledger_entries`
- Every transfer's total debits equal total credits
- Zero deadlocks and zero unexpected errors

---

## Running Automated Tests

```bash
php artisan test
```

---

## Why We Built It This Way (Design Notes)

1. **Integer minor units (`BIGINT UNSIGNED`) instead of floats**
   All amounts are converted once at the API boundary (`App\Support\Money`) into integer minor units (paise/cents). This eliminates floating-point rounding bugs (`0.1 + 0.2`) and lets MySQL's `UNSIGNED` column act as a database-level last line of defense against negative balances.

2. **Row-level pessimistic locking (`SELECT ... FOR UPDATE`)**
   Inside `DB::transaction(..., attempts: 5)`, we lock participating wallet rows with `lockForUpdate()` before checking the sender's balance. Even if 50 requests arrive in the same millisecond, InnoDB serializes them on the sender's wallet row so the balance check and deduction are strictly atomic.

3. **Zero deadlocks on concurrent A→B and B→A transfers**
   Deadlocks happen when Transaction 1 locks Wallet A then waits for Wallet B while Transaction 2 locks Wallet B then waits for Wallet A. We prevent this by sorting all participating wallet IDs (`sort($walletIds)`) and locking them in ascending ID order in a single `WHERE id IN (...) ORDER BY id FOR UPDATE` query. Both A→B and B→A always lock the smaller wallet ID first.

4. **Atomic, race-safe idempotency without InnoDB gap-lock deadlocks**
   - `idempotency_keys` has a composite `UNIQUE(user_id, endpoint, key)` constraint plus a SHA-256 `request_hash`.
   - Inside the transaction, we check `idempotency_keys` **after** locking the wallet row and **before** checking the balance. That ensures:
     - Retrying a transfer after the sender's balance dropped replays the original `201` success instead of falsely returning "Insufficient balance".
     - Using a plain read (not `FOR UPDATE`) on `idempotency_keys` after the wallet lock avoids InnoDB gap-lock deadlocks between concurrent transfers while still reading committed retries.
   - As a belt-and-suspenders guard, we also catch `UniqueConstraintViolationException` and replay the committed record.

5. **Proper double-entry ledger (`wallet_transactions` + `ledger_entries`)**
   We never just mutate `wallets.balance`. Every deposit writes a `credit` ledger row, and every transfer writes balanced `debit` + `credit` rows (and fee `debit` + `fee_income` rows when fees are enabled), each storing an immutable `balance_after` snapshot. `wallets.balance` is always provably equal to `SUM(credits) - SUM(debits)`.

6. **Transfer charges (kept flexible by design)**
   Since transfer fees are not finalized yet, `config/wallet.php` defaults to `WALLET_TRANSFER_FEE_TYPE=none` (`0.00`). Flat and percentage fees are already supported in one isolated method (`WalletService::calculateTransferFee()`) and credited to a dedicated system fee wallet (`is_system = true`) with full ledger entries—so enabling or changing pricing rules takes a single edit without touching locking or ledger logic.

---

## Codebase Map

| File | Responsibility |
| :--- | :--- |
| `app/Services/WalletService.php` | Core deposit, transfer, fee calculation, locking, idempotency, and history logic |
| `app/Support/Money.php` | Exact string-to-minor-units (`paise`/`cents`) conversion |
| `config/wallet.php` | Currency & transfer fee configuration (`none`, `flat`, `percentage`) |
| `app/Http/Controllers/Api/WalletController.php` | Thin HTTP layer for `/api/wallet/*` |
| `app/Http/Requests/*` | Validation rules & `Idempotency-Key` header extraction |
| `app/Http/Middleware/BasicApiAuth.php` | Stateless HTTP Basic Auth returning JSON `401` |
| `app/Console/Commands/WalletStressTestCommand.php` | Parallel 5,000-transfer runner + ledger/balance audit |
| `tests/Feature/WalletApiTest.php` | End-to-end Pest API tests |
