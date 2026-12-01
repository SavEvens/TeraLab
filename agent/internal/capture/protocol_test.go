// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"encoding/json"
	"errors"
	"io"
	"strings"
	"testing"
)

func ekRecord(number int) string {
	return `{"index":{"_index":"packets"}}` + "\n" +
		`{"timestamp":"2026-12-01T00:00:00Z","layers":{"frame":{"frame.number":"` + itoa(number) +
		`","frame.len":"98","frame.info":"Echo (ping) request","frame.hex":"00 0a !!!"},` +
		`"eth":{"eth.src":"aa:bb:cc:dd:ee:ff","eth.dst":"11:22:33:44:55:66"},` +
		`"ip":{"ip.src":"10.0.0.1","ip.dst":"10.0.0.2"},"icmp":{"type":"8"}}}` + "\n"
}

func itoa(value int) string {
	if value == 0 {
		return "0"
	}
	var digits []byte
	for value > 0 {
		digits = append([]byte{byte('0' + value%10)}, digits...)
		value /= 10
	}
	return string(digits)
}

func TestReadEKHandlesIndexFragmentedAndCoalescedRecords(t *testing.T) {
	stream := ekRecord(1) + ekRecord(2)
	// Force fragmentation inside the first JSON object.
	split := strings.Index(stream, "timestamp") + 4
	reader := io.MultiReader(strings.NewReader(stream[:split]), strings.NewReader(stream[split:]))
	var packets []PacketData
	if err := ReadEK(reader, func(packet PacketData) error {
		packets = append(packets, packet)
		return nil
	}); err != nil {
		t.Fatalf("ReadEK: %v", err)
	}
	if len(packets) != 2 {
		t.Fatalf("got %d packets, want 2", len(packets))
	}
	if packets[0].Number != 1 || packets[1].Number != 2 {
		t.Fatalf("packet numbers = %d,%d", packets[0].Number, packets[1].Number)
	}
	if packets[0].Length != 98 || packets[0].Timestamp != "2026-12-01T00:00:00Z" {
		t.Fatalf("bad normalization: %#v", packets[0])
	}
	if packets[0].Summary.Source != "10.0.0.1" || packets[0].Summary.Destination != "10.0.0.2" ||
		packets[0].Summary.Protocol != "icmp" || packets[0].Summary.Info != "Echo (ping) request" {
		t.Fatalf("bad summary: %#v", packets[0].Summary)
	}
	if packets[0].Hex != "00 0a" {
		t.Fatalf("bad hex normalization: %q", packets[0].Hex)
	}
	if len(packets[0].Tree) != 4 {
		t.Fatalf("tree layers = %d, want 4", len(packets[0].Tree))
	}

	coalesced := `{"index":{}} {"timestamp":"t1","layers":{"frame":{"frame.number":"7"}}}` +
		`{"timestamp":"t2","layers":{"frame":{"frame.number":"8"}}}`
	var merged []PacketData
	if err := ReadEK(strings.NewReader(coalesced), func(packet PacketData) error {
		merged = append(merged, packet)
		return nil
	}); err != nil {
		t.Fatalf("coalesced ReadEK: %v", err)
	}
	if len(merged) != 2 || merged[0].Number != 7 || merged[1].Number != 8 {
		t.Fatalf("coalesced packets = %#v", merged)
	}
}

func TestReadEKRejectsMalformedAndOversizeRecords(t *testing.T) {
	var count int
	err := ReadEK(strings.NewReader("{\"layers\":{"), func(PacketData) error { count++; return nil })
	if !errors.Is(err, ErrEKMalformed) {
		t.Fatalf("malformed error = %v", err)
	}
	if count != 0 {
		t.Fatalf("malformed record emitted %d packets", count)
	}
	oversize := `{"layers":{"frame":{"frame.info":"` + strings.Repeat("x", maxEKLine+1) + `"}}}`
	err = ReadEK(strings.NewReader(oversize), func(PacketData) error { count++; return nil })
	if !errors.Is(err, ErrEKTooLarge) {
		t.Fatalf("oversize error = %v", err)
	}
	if count != 0 {
		t.Fatalf("oversize record emitted %d packets", count)
	}
}

func TestNormalizationIsBoundedAndSafe(t *testing.T) {
	var record strings.Builder
	record.WriteString(`{"timestamp":"t","layers":{"frame":{"frame.number":"9","frame.len":"100",`)
	for index := 0; index < 500; index++ {
		if index > 0 {
			record.WriteByte(',')
		}
		record.WriteString(`"field.` + itoa(index) + `":"value-<script>alert(1)</script>` + strings.Repeat("z", 300) + `"`)
	}
	record.WriteString(`}}}`)
	var packets []PacketData
	if err := ReadEK(strings.NewReader(record.String()), func(packet PacketData) error {
		packets = append(packets, packet)
		return nil
	}); err != nil {
		t.Fatalf("ReadEK: %v", err)
	}
	if len(packets) != 1 {
		t.Fatalf("packets = %d", len(packets))
	}
	nodes, runes := 0, 0
	var walk func([]TreeNode)
	walk = func(items []TreeNode) {
		for _, item := range items {
			nodes++
			runes += len([]rune(item.Label))
			walk(item.Children)
		}
	}
	walk(packets[0].Tree)
	if nodes > maxTreeNodes {
		t.Fatalf("tree nodes = %d, cap = %d", nodes, maxTreeNodes)
	}
	if runes > maxTreeNodes*maxStringRunes {
		t.Fatalf("tree content = %d runes, cap = %d", runes, maxTreeNodes*maxStringRunes)
	}
	for _, item := range packets[0].Tree {
		for _, character := range item.Label {
			if character < 0x20 || character == 0x7f {
				t.Fatalf("control character survived normalization: %q", item.Label)
			}
		}
		if len([]rune(item.Label)) > maxStringRunes {
			t.Fatalf("label is not bounded: %d runes", len([]rune(item.Label)))
		}
	}
}

func TestEventEnvelopeFieldNames(t *testing.T) {
	event := Event{
		V: EventVersion, Type: EventPacket, ID: "0123456789abcdef0123456789abcdef", Seq: 3,
		Data: PacketData{Number: 1, Timestamp: "t", Length: 98, Summary: Summary{Protocol: "icmp"},
			Tree: []TreeNode{}, Hex: "00"},
	}
	body, err := json.Marshal(event)
	if err != nil {
		t.Fatal(err)
	}
	var decoded map[string]json.RawMessage
	if err := json.Unmarshal(body, &decoded); err != nil {
		t.Fatal(err)
	}
	for _, field := range []string{"v", "type", "id", "seq", "data"} {
		if _, ok := decoded[field]; !ok {
			t.Fatalf("envelope missing %q: %s", field, body)
		}
	}
	if len(decoded) != 5 {
		t.Fatalf("unexpected envelope fields: %s", body)
	}
	var data map[string]json.RawMessage
	if err := json.Unmarshal(decoded["data"], &data); err != nil {
		t.Fatal(err)
	}
	for _, field := range []string{"number", "timestamp", "length", "summary", "tree", "hex"} {
		if _, ok := data[field]; !ok {
			t.Fatalf("packet data missing %q: %s", field, body)
		}
	}
	var summary map[string]json.RawMessage
	if err := json.Unmarshal(data["summary"], &summary); err != nil {
		t.Fatal(err)
	}
	for _, field := range []string{"source", "destination", "protocol", "info"} {
		if _, ok := summary[field]; !ok {
			t.Fatalf("summary missing %q: %s", field, body)
		}
	}
}
