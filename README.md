# LearnWithCats

Learn the ideas behind coding by writing cats.

You describe a cat in a tiny language, watch it walk across the screen in coloured ASCII art, and see the same program written in Python, JavaScript, C, C++ and Rust. The cats follow simplified real cat genetics, so some cats are impossible, and the error messages explain why.

**Play it at <https://learnwithcats.mythingsai.com>.** Nothing to install. The rest of this page is for people who want to read the code, change it or host their own copy.

> **Status:** online since December 2026. The cat generator and the shared square both work at the address above.

| The shared square | The same cat in Rust |
| --- | --- |
| ![The shared square: cats on three planes and the list of living cats](docs/screenshots/square.png) | ![The Rust panel showing the cat Briciola](docs/screenshots/rust-panel.png) |
| **A genetics error (Italian interface)** | **The cemetery** |
| ![A male cat can't be orange and black: the error explains the X chromosome](docs/screenshots/genetics-error-it.png) | ![Tombstones with face, name and dates](docs/screenshots/cemetery.png) |

Screenshots were taken in preview mode, where the other players are pretend neighbours.

## What it does

```
cat Torta
  sex: female
  colors: orange, black, white
  eyes: happy
  tail: long
```

- **Write a cat.** One line starts a cat, then one property per line. Anything you leave out is picked from the cat's name, so the same name always gives the same cat.
- **Watch it.** The cat is drawn from interchangeable ASCII parts (ears, eyes, mouth, body, tail, legs), filled with its coat colours, and it walks, sits and sleeps.
- **Compare.** The same program is shown in Python, JavaScript, C, C++ and Rust. R, Fortran and Go are listed as "maybe coming soon". Click a line of your program to highlight the matching lines.
- **Learn from errors.** Typos get a "did you mean". Impossible cats get a genetics lesson: for example, a male cat can't be orange and black, because the orange gene is on the X chromosome and males have only one X.
- **Write in a real language.** Switch the editor to Python, JavaScript, C, C++ or Rust and you get many more options: eye colour (even odd eyes), tabby type, weight, collar, bell, bow, hat, speed, sleepiness, friendliness, and `meow("…")` for a speech bubble. Mistakes get explanations about the language itself: quotes, `True` vs `true`, semicolons, `new`, enum constants, variables used before they exist, and in Rust `let mut` and a cat that already belongs to the world.
- **Unlock special felines.** Press Run to count your cats. Five cats and five different advanced options in a language master it: Python unlocks the lion, JavaScript the cheetah, C the lynx, C++ the tiger, Rust the caracal. Master Python, JavaScript, C and C++ for the snow leopard. Progress is saved in your browser.
- **Put your cats in the square.** After a Run, your cats can join a square shared by everyone who plays, drawn on three planes from far to near. Each player can have 3 living cats there. Cats live 6 to 10 real days, depending on their longevity gene: they start as small kittens, slow down when old, and then rest in the cemetery, under a tombstone with their face, name and dates. Adult couples sometimes have kittens, which inherit one copy of each gene from each parent.
- **Take your cats home.** A player can take their own living cats home from the square. A cat at home is not deleted: it keeps growing older, only its owner sees it, and it can go back to the square while it is alive, with the same rules as a new cat (a free name, 3 grown-up cats per player). Cats at home don't have kittens, and a cat hidden by reports can't be taken home.
- **Kind names only.** Names of cats and players are checked against a list of swear words and racist, xenophobic and sexist terms in English and Italian (`data/blocked-words.json`), and anyone can report a name. A cat reported from 3 different internet connections disappears, and its name can't be used again while it is still in the database. Names use plain Latin letters and the accented letters of European languages only, so look-alike letters from other alphabets can't hide a bad word.
- **Safe to share.** The server trusts nothing it receives: it works out kittens by itself, limits what one internet connection can do in a day, and keeps cats only until they leave the cemetery.
- **English or Italian.** The interface and the language keywords work in both (`cat` / `gatto`, `eyes` / `occhi`…). Switching language rewrites your program.

### The genetics

Each cat has a small DNA string, for example `XO Xo | DD | aa | Ss | L3 L1`:

| Gene | Effect |
| --- | --- |
| O (on the X chromosome) | orange or black-based; a female with one of each is tortoiseshell |
| D | `dd` dilutes black to grey and orange to cream |
| A | tabby stripes, or solid with `aa`; orange cats always show stripes |
| S | white spots, more with `SS`; tortoiseshell plus white is calico |
| L | longevity; lifespan is 4 + L1 + L2 days (used by the shared world) |

## Run it

It is a static web page with no build step and no dependencies.

```sh
git clone https://github.com/AleDevi/learnwithcats.git
cd learnwithcats
python3 -m http.server 8000
```

Then open <http://localhost:8000>. (Opening `index.html` directly from disk does not work, because browsers block JavaScript modules on `file://` pages.)

Without the PHP API, the square works in **preview mode**: it lives only in your browser, with a few pretend neighbours.

### Run it with the shared world

The shared world needs PHP 8.1+ with PDO, and MySQL (or SQLite for a quick local try).

1. Copy `api/config.example.php` to `api/config.php` and fill in the database and a long random salt. This file is never committed.
2. With MySQL, run `api/schema.sql` once (for example in phpMyAdmin). With SQLite, the tables are created on first use.
3. Serve the folder with PHP, for example `php -S localhost:8000`.

All the rules of life (age, death, kittens) are computed from timestamps in `js/world/life.js`, so every browser sees the same world. The server only stores cats and checks that every request follows the rules: valid genes, kind names, 3 living cats per player, kittens whose genes really come from their parents.

### Hosting your own copy

Any web host with PHP 8.1+ and MySQL works. Create a database and run `api/schema.sql` in it, copy `api/config.example.php` to `api/config.php` with your database values and a long random salt, then upload all the files. Keep `config.php` out of Git.

`.github/workflows/deploy.yml` is the workflow used for the official site: it uploads the game over SFTP when started by hand from the Actions tab, after the tests pass. To use it in a fork, add your own SFTP details as repository secrets (the names are listed at the top of the file). The upload is `scripts/deploy-sftp.sh`: it never deletes files, writes only inside the folder of `IONOS_SFTP_PATH`, and stops if that path is empty, `/`, or doesn't end in `learnwithcats`.

### Tests

Needs Node.js 18 or newer:

```sh
npm test
```

### Known limits

No filter is complete: players invent new spellings faster than any word list grows, so the report button is part of the protection, not an extra. These risks are known and accepted for a small game without accounts:

- **Hiding someone else's cat.** Anyone who can use 3 different internet connections (home, phone, school) can hide another player's cat with reports. It is only hidden, never deleted, and the person running the server can show it again.
- **A player is just an id in the browser.** There are no accounts: a player is a random id kept in the browser's storage. Whoever gets that id (from the device, or through a bug that lets them run code on the page) can act as that player, including taking their cats home (never deleting them). The id is never shown by the API.
- **Shared connections.** A whole class on one school network counts as one internet connection, for the daily limits and for reports.

## Project layout

| Path | What it holds |
| --- | --- |
| `index.html`, `css/style.css` | the page |
| `js/words.js` | keywords and values in English and Italian |
| `js/parser.js` | reads the cat language |
| `js/lang/tokens.js`, `js/lang/real.js` | read the small part of Python, JavaScript, C, C++ and Rust the game uses |
| `js/program.js` | one entry point for all languages, plus the feline locks |
| `js/progress.js` | mastery and unlocked felines |
| `js/genetics.js` | genes, coat colours, DNA string, lifespan |
| `js/cat.js` | the "cat function": draws a cat from its parts |
| `js/translate.js` | writes the same cats in all five languages |
| `js/i18n.js` | interface text, messages, examples |
| `js/cat.js`, `js/motion.js`, `js/html.js` | drawing and moving cats |
| `js/world/life.js` | age, death, litters and inheritance |
| `js/world/store.js` | the shared world (PHP API) or a preview world in the browser |
| `js/world/view.js` | the square, the list of living cats, the cats at home, the cemetery |
| `js/world/moderation.js`, `data/blocked-words.json` | the name filter |
| `api/` | the PHP API and the database schema |
| `js/app.js` | connects everything and animates the stage |
| `tests/` | tests for the readers, genetics, drawing, translations, mastery, life in the world, the name filter and the PHP API (`api.test.js`, run when PHP with SQLite is installed) |

## How it was made, and the AI inside

This project is part of [My things (with) AI](https://mythingsai.com). The idea, the decisions and the testing are by Ale. The design and the code were written with **Claude** (Anthropic), used through Claude Code in a claude.ai project, with a paid Claude subscription (Pro). Web searches for similar projects were also done by Claude.

## Licence

[MIT](LICENSE)
