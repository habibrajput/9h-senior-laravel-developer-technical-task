# Senior Laravel Developer Task (Habib Ur Rehman)

**Time spent:** ~2.5 hours

## What's Included

1. **ARCHITECTURE.md** - System design strategy
2. **OrderService.php** - Code example (Service + Controller + ApiResponse)
3. **TRADEOFFS.md** - Decisions and what to avoid

## Key Recommendations

**Structure:** Domain-based folders (Orders/, Products/, Users/)

**Refactor first:** Orders (revenue-critical, complex, performance-sensitive, add Sentry → Slack alerts (as needed) for error tracking)

**Performance:** Indexes → Caching → Queues (in that order)

**API Responses:** Unified structure critical for multi-client apps

## Code Example Highlights

- Service handles business logic with clear steps
- Controller is thin (HTTP concerns only)
- Transactions ensure data consistency
- Events allow async side effects
- ApiResponse ensures consistent JSON structure

## My Philosophy

Start simple. Add complexity only when data proves you need it.

The goal isn't perfect architecture, it's sustainable growth with clear paths to scale when needed.
