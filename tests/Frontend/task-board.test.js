import assert from 'node:assert/strict';
import { test } from 'node:test';
import { moveCard, parseRepairMemo, taskBoard } from '../../resources/js/task-board.js';

test('移動は DOM を戻してから ID・版・移動先だけを送る。列内の並べ替えは送らない', () => {
    const item = { dataset: { card: 'example', version: '3' } };
    const steps = [];
    const from = { children: ['next'], insertBefore: (node, at) => steps.push([node, at]) };
    const move = (...args) => steps.push(args);
    moveCard({ from, to: from, item }, move);
    moveCard({ from, to: { dataset: { lane: 'waiting' } }, item, oldIndex: 0 }, move);
    assert.deepEqual(steps, [[item, 'next'], ['example', 3, 'waiting']]);
});

test('引継ぎとHPのひな形を入れ、書きかけのメモは消さない', () => {
    const ui = taskBoard();
    ui.$wire = { kind: 'handover', notes: '' };
    ui.fillNotes();
    assert.match(ui.$wire.notes, /判断の基準/);
    ui.$wire.kind = 'website';
    ui.fillNotes();
    assert.match(ui.$wire.notes, /判断の基準/);
    ui.$wire.notes = '';
    ui.fillNotes();
    assert.match(ui.$wire.notes, /機械名・型式/);
});

test('相談メモの項目を下書きに写し、メールの署名や他の項目は取り込まない', () => {
    const memo = '【機械名・型式】\r\nショベル\r\n\r\n【ご相談内容】\r\n補修の相談\r\n\r\n【場所】\r\n岩手町\r\n\r\n返信先 example@example.com';
    assert.deepEqual(parseRepairMemo(memo), { title: 'ショベルの相談', notes: '機械名・型式　ショベル\nご相談内容　補修の相談\n場所　岩手町' });
    assert.equal(parseRepairMemo('一般の連絡メモ'), null);
    assert.equal(parseRepairMemo('【ご相談内容】\nexample@example.org'), null);
    assert.equal(parseRepairMemo('【ご相談内容】\n折り返し 000-0000-0000'), null);
    const ui = taskBoard();
    ui.$wire = { title: '入力済み', notes: '' };
    assert.equal(ui.importMemo({ value: memo }), true);
    assert.equal(ui.$wire.title, '入力済み');
    assert.equal(ui.importMemo({ value: memo }), false);
});

test('空行のない未知の見出しや署名を入れず、区別できない段落を勝手に切り捨てない', () => {
    const memo = '【ご相談内容】\n補修\n【氏名】\n架空 太郎\n【場所】岩手町\n--\n架空の署名';
    assert.deepEqual(parseRepairMemo(memo), { title: '修理の相談', notes: 'ご相談内容　補修\n場所　岩手町' });
    assert.equal(parseRepairMemo('【ご相談内容】\n相談１\n\n相談２'), null);
    assert.equal(parseRepairMemo('【ご相談内容】\n相談１\n【ご相談内容】\n相談２'), null);
});
