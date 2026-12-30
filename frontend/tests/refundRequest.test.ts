import {strict as assert} from "node:assert";
import {test} from "node:test";
import {isTerminalRefundFailure} from "../src/utilites/refundRequest.ts";

test("only resets a request ID for a confirmed terminal refund failure", () => {
    assert.equal(isTerminalRefundFailure({response: {status: 422, data: {error_code: 'REFUND_REQUEST_FAILED'}}}), true);
    assert.equal(isTerminalRefundFailure({response: {status: 422, data: {error_code: 'REFUND_PENDING'}}}), false);
    assert.equal(isTerminalRefundFailure({response: {status: 500, data: {error_code: 'REFUND_REQUEST_FAILED'}}}), false);
    assert.equal(isTerminalRefundFailure({response: {status: 503}}), false);
    assert.equal(isTerminalRefundFailure(new Error('Network error')), false);
    assert.equal(isTerminalRefundFailure(null), false);
});
