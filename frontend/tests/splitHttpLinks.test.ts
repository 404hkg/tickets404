import {strict as assert} from "node:assert";
import {test} from "node:test";
import {splitHttpLinks} from "../src/utilites/splitHttpLinks.ts";

test("pier remarks link only HTTP URLs and preserve surrounding text", () => {
    assert.deepEqual(splitHttpLinks('Board at Pier 3: https://maps.example/3?x=1&y=2. See http://example.com!'), [
        {text: 'Board at Pier 3: '},
        {text: 'https://maps.example/3?x=1&y=2', url: 'https://maps.example/3?x=1&y=2'},
        {text: '. See '},
        {text: 'http://example.com', url: 'http://example.com'},
        {text: '!'},
    ]);
    assert.deepEqual(splitHttpLinks('javascript:alert(1) <script>'), [{text: 'javascript:alert(1) <script>'}]);
});
