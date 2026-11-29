# Textbook review exercises

The solved review exercise at the end of each textbook unit (decision #44, QUESTIONS #78).

## Where the files go

```
content/textbook/grade12/mathematics/review-u1.yaml   (Unit 1)
content/textbook/grade12/mathematics/review-u1.pdf    (Unit 1 solved PDF, optional)
content/textbook/grade12/mathematics/review-u2.yaml   (Unit 2)
...
```

`content/textbook/` is **ignored by git** while the repository is public: the files hold the
real textbook questions. Keep them on your PC and on the server, and back them up.

## Import

Run the normal content import first (so the units exist), then:

```bash
cd backend
php artisan content:import-textbook
```

Every file is checked first. If any file has a problem, nothing is imported and every problem
is listed. Running it again changes only what changed; a removed file removes that unit's review.

## File format

```yaml
source:
  book: Mathematics Student Textbook, Grade 12 (Ministry of Education, 2023)
  unit: 1                       # must match the number in the file name
  pages: 57–60
  conventions: '...'            # optional: formulas the solutions use (shown in the app)
items:
  - ref: "1"
    question: 'Question text, word for word, maths in $...$'
    table: {Class: [15-20, 20-25], f: [8, 21]}   # optional, rows the same length
    figure: Figure 2.40          # optional
    note: '...'                  # optional
    book_error: true             # optional: cannot be solved as printed (explain in note)
    steps: ['step 1', 'step 2']
    answer: 'final answer'
    parts:                       # optional: a, b, c ...
      - ref: a
        question: '...'
        steps: ['...']
        answer: '...'
```

## In the app

Study → subject → unit → **Review exercise (textbook)**. Solutions stay hidden until the student
taps **Show solution**. The review works offline after it was opened once.

## Solved PDF (one per unit)

**Easiest: put it in the folder.** Name it `review-u<unit>.pdf` next to `review-u<unit>.yaml` and
run `php artisan content:import-textbook`. The import checks it is a real PDF (at most 20 MB) and
stores it; a PDF without its YAML file stops the import. Running it again with the same PDF changes
nothing (phones keep their copy); a changed PDF replaces the old one. When the folder has no PDF for
a unit, a PDF uploaded in Nova stays. When both exist, the folder's PDF wins at the next import.
Sub-folders inside a subject folder are ignored.

**Or upload it in Nova:**

1. Nova → Content → **Textbook reviews** → open the unit → Edit.
2. **Solved PDF**: choose the file (PDF only, at most 20 MB) → Update.
3. The app shows a PDF button in the review's top bar. The student taps it and the PDF streams
   from the server (online only, free for every student, never public on the web).

Uploading a new PDF replaces the old file (the phone fetches the new one). **Delete** on the
field removes the PDF and the button. The PDFs are kept in the server's private storage
(`storage/app/private/textbook-pdfs`), not in git: include `storage/` in your backups.

The Grade 12 Mathematics PDFs are on your PC as `content/textbook/grade12/mathematics/review-u1.pdf`
… `review-u5.pdf`, so the import picks them up.

On shared hosting, PHP must accept the upload: `upload_max_filesize` and `post_max_size` of at
least 20M (cPanel → Select PHP Version → Options). The Maths PDFs are 170–340 KB, so the usual
default of 2M is already enough for them.

