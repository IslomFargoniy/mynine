<?php

namespace App\Services\Import;

/**
 * The instructions of the Mock Bank "Import from PDF" calls, shared by every provider that reads the PDF
 * itself (GeminiService, ClaudeService), so a fix to the wording reaches all of them.
 */
class ImportPrompts
{
    /**
     * @param  array<int, int>  $onlyNumbers
     */
    public static function module(string $module, string $scope, bool $hasKey, array $onlyNumbers): string
    {
        $reading = $module === 'Reading';
        $total = $reading ? 'a full Reading paper has 3 passages (one part per passage, named "Passage 1", "Passage 2", "Passage 3") and questions 1-40' : 'a full Listening paper has 4 parts (named "Part 1" ... "Part 4") and questions 1-40';

        $passageRule = $reading
            ? '- "passage_html": the COMPLETE reading passage of that part as clean HTML (<h3> for the title, <p> per paragraph; keep paragraph letters such as "A", "B" at the start of their paragraph as <strong>A</strong>). Copy every sentence word for word — do not shorten, summarise or correct it. Do not include the questions.'
            : '- "passage_html": always "" for Listening.';

        if ($onlyNumbers !== []) {
            $list = implode(', ', $onlyNumbers);
            $focus = <<<EOT
FOLLOW-UP REQUEST: an earlier pass missed questions {$list}. Return ONLY the task sections that contain these question numbers (with their full instructions, option lists and content), inside the part / passage they belong to ("name" as above). Use "passage_html": "" (the passage is already stored). Include "answers" only for these numbers.
EOT;
        } else {
            $focus = "Process {$scope}. {$total}. EVERY question number in that range must appear exactly once — go through the paper task by task and check that no numbered question or gap is skipped (gap-fill summaries, notes, tables, flow-charts and forms count: each numbered gap is a question).";
        }

        $keyRule = $hasKey
            ? 'Take the answers ONLY from the attached ANSWER KEY (never guess or solve the questions). Use only its '.$module.' section; Reading and Listening both number their questions from 1.'
            : 'No separate answer key was uploaded. If the question paper itself contains an answer key (usually at the end) use it; otherwise return "answers": [].';

        return <<<EOT
Convert the attached IELTS {$module} question paper into JSON for a test database. Read the PDF layout carefully: tables, two-column forms, boxes of options and gap-fill blocks.
{$focus}

Return ONE JSON object with:
- "answers": list of {"number": N, "answer": "..."} for the question numbers you return.
- "parts": list of parts in paper order. Each part: "name", "passage_html", "sections" (the tasks of that part in paper order).

Rules for "parts":
- "name": "Part N" for Listening, "Passage N" for Reading.
{$passageRule}
- Each section is one task ("Questions 14-18 ..."). Fields: "question_type", "instructions_html", "content_html", "from_option", "to_option", "options", "questions".
- "question_type" is one of: multiple_choice, multiple_response, true_false, yes_no, fill_blank, matching, complete_section, drag_and_drop.
- "instructions_html": the task heading and instructions ("<p><strong>Questions 1-10</strong></p><p>Complete the notes below.</p><p>Write ONE WORD AND/OR A NUMBER for each answer.</p>"), plus for matching tasks the full list / box of options with their letters or roman numerals ("<ul><li>A doesn't have a long wait</li>...</ul>"). Clean HTML only: <p>, <strong>, <em>, <ul><li>, <table>.
- Question "text" is plain text without the question number. Ignore cover pages, candidate instructions, page numbers, copyright lines and already answered "Example" rows.

How to model each task:
- Notes / form / table / flow-chart / summary / sentence completion where the gaps are inside a block of text: "complete_section". Put the whole block (title, labels, bullet points, table rows) in "content_html" as clean HTML and write each gap as the marker [[N]] (N = its question number), e.g. "<p>Phone number: [[1]] (mobile)</p>". Drop the dotted lines and the printed gap number. For two-column forms put each label next to its value. "questions": one {"numbers":[N],"text":"","options":[]} per gap, in order. Every gap of the block needs its [[N]] marker in "content_html".
- Separate sentences, each with one gap: "fill_blank"; "text" is the sentence with the gap written as [[N]].
- Choose ONE letter (A, B, C or D): "multiple_choice"; "text" = the question stem; "options" = ALL option texts WITHOUT their letters, in order.
- Choose TWO (or THREE) letters from a list (e.g. "Choose TWO letters, A-E" for questions 27 and 28): "multiple_response"; ONE question whose "numbers" lists all its numbers (e.g. [27, 28]); "text" = the question; "options" = ALL the listed option texts (e.g. the five texts A-E) without letters. Never leave "options" empty.
- TRUE / FALSE / NOT GIVEN: "true_false"; YES / NO / NOT GIVEN: "yes_no"; one question per statement, "text" = the statement, "options": [].
- Matching (information to paragraphs, headings, features, people, places on a map/plan, sentence endings, "choose answers from the box and write the letter"): "matching"; "from_option"/"to_option" = first and last option letter (e.g. "A" and "G"; roman numerals "i"/"x" for heading lists); the full option list goes into "instructions_html"; one question per numbered item, "text" = the item.
- Summary completion with a box of words/phrases labelled with letters: "drag_and_drop"; "content_html" with [[N]] markers like complete_section; "options" = the box items without letters, in box order.
- "from_option"/"to_option" are null except for matching. Section "options" is [] except for drag_and_drop.

Rules for "answers":
- {$keyRule}
- Copy each answer exactly as printed. If the key's text lost its spaces, restore only the spaces between separate words ("visualmemory" -> "visual memory", "NOTGIVEN" -> "NOT GIVEN"); never split a single or compound word ("firewood", "weight-training" stay as they are). Keep alternatives separated by "/" ("gray/grey") and optional words in round brackets ("(migration) direction").
- Letters stay single letters ("C"); TRUE/FALSE/NOT GIVEN and YES/NO/NOT GIVEN as written.
- "27&28 in either order: A, C" means {"number":27,"answer":"A"}, {"number":28,"answer":"C"}. Keys sometimes print the wrong numbers for the second either-order pair (e.g. "27&28" twice); assign each pair, in order, to the next choose-TWO question of the paper (e.g. 29 and 30).
EOT;
    }

    /**
     * Instructions for a Writing paper (Task 1 + Task 2).
     */
    public static function writing(): string
    {
        return <<<'EOT'
Convert the attached IELTS Writing question paper into JSON for a test database. A Writing paper has exactly two tasks: Task 1 (Academic: a graph / chart / table / map / process diagram to describe; General Training: a letter to write) and Task 2 (an essay).

Return ONE JSON object with "tasks": a list with one object per task, in order, with:
- "number": 1 or 2.
- "page": the 1-based page number of the PDF on which this task (for Task 1: its graph / chart / table / map / diagram) is printed. Count every page of the file, including cover pages.
- "minutes": the time the paper gives for the task ("You should spend about 20 minutes on this task." -> 20).
- "min_words": the minimum number of words ("Write at least 150 words." -> 150).
- "prompt_html": the task text exactly as printed, word for word, as clean HTML (<p> per paragraph, <strong>/<em> as printed, <ul><li> for bullet points of a letter task). Include the description of the visual or the situation, the instruction ("Summarise the information by selecting and reporting the main features, and make comparisons where relevant.", "Write a letter...", the bullet points, "Begin your letter as follows: Dear ...,") and for Task 2 the topic / question and the closing instruction ("Give reasons for your answer and include any relevant examples from your own knowledge or experience."). Keep the paper's reading order even when the PDF text is laid out out of order. Do NOT include the "WRITING TASK N" heading, the "You should spend about N minutes on this task." line, the "Write at least N words." line, page numbers, cover-page instructions or copyright lines. Do not describe the picture in this text.
- "visual_kind": for Task 1: "line_graph", "bar_chart", "pie_chart", "table", "map", "process_diagram", "mixed" (several charts), "letter" (General Training letter task, no picture) or "other"; for Task 2: "none".
- "visual_description": for a Task 1 picture, a factual alt text of 1-3 sentences (what is shown, axes / categories / units, time span, labelled stages or places) that lets someone who cannot see the picture understand it; do not interpret trends beyond what is labelled. "" for a letter and for Task 2.
- "visual_box": for a Task 1 picture, its bounding box on that page as [ymin, xmin, ymax, xmax] in 0-1000 page coordinates (0,0 = top-left corner of the page), covering the whole picture with its title, legend, axis labels and key but not the task text above it; [] when there is no picture.
EOT;
    }
}
