## 0 simulate() via reflection vs resolve(): attacker wins out of 200, same seed (must be equal)

| cell | seed | simulate() wins | resolve() wins |
|---|---|---|---|
| L6 v natural L6 | 101 | 137 | 137 |
| L6 v natural L6 | 202 | 149 | 149 |
| L6 v natural L6 | 303 | 131 | 131 |
| L3 v evasive L3 | 101 | 0 | 0 |
| L3 v evasive L3 | 202 | 0 | 0 |
| L3 v evasive L3 | 303 | 0 | 0 |
| L10 v natural L11 | 101 | 15 | 15 |
| L10 v natural L11 | 202 | 27 | 27 |
| L10 v natural L11 | 303 | 22 | 22 |

