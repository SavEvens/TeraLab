// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"sort"
	"strconv"
	"strings"
	"unicode/utf8"
)

// Event envelope version. The shape and field names are stable: UI clients
// switch on "type" and ignore unknown fields. Binary WebSocket frames are
// unmodified pcapng and are not described by this envelope.
const EventVersion = 1

const (
	EventReady  = "ready"
	EventPacket = "packet"
	EventStatus = "status"
	EventEnd    = "end"
	EventError  = "error"
)

// Terminal end reasons. "complete" is true only for a clean user stop or an
// intentional automatic limit; unexpected closures use error/partial events.
const (
	EndUser          = "user"
	EndPacketLimit   = "packet_limit"
	EndByteLimit     = "byte_limit"
	EndTimeLimit     = "time_limit"
	EndNodeStopped   = "node_stopped"
	EndDisconnect    = "disconnect"
	EndBackpressure  = "backpressure"
	EndAgentShutdown = "agent_shutdown"
	EndError         = "error"
)

// Safe error codes. TShark/dumpcap stderr is never forwarded to a client.
const (
	ErrCodeDissector = "dissector_error"
	ErrCodeCapture   = "capture_error"
	ErrCodeStartup   = "startup_failed"
)

// Event is the versioned text-frame envelope.
type Event struct {
	V    int    `json:"v"`
	Type string `json:"type"`
	ID   string `json:"id"`
	Seq  uint64 `json:"seq"`
	Data any    `json:"data"`
}

// LimitData mirrors the negotiated effective limits.
type LimitData struct {
	MaxPackets int `json:"max_packets"`
	MaxBytes   int `json:"max_bytes"`
	MaxSeconds int `json:"max_seconds"`
	Snaplen    int `json:"snaplen"`
}

func limitsOf(options Options) LimitData {
	return LimitData{
		MaxPackets: options.MaxPackets,
		MaxBytes:   options.MaxBytes,
		MaxSeconds: options.MaxSeconds,
		Snaplen:    options.Snaplen,
	}
}

// ReadyData is supplied to the browser once processes have started cleanly.
type ReadyData struct {
	Format         string    `json:"format"`
	Lab            string    `json:"lab"`
	Node           string    `json:"node"`
	Interface      string    `json:"interface"`
	InterfaceIndex int       `json:"interface_index"`
	Limits         LimitData `json:"limits"`
}

// Summary columns, rendered as text by the UI.
type Summary struct {
	Source      string `json:"source"`
	Destination string `json:"destination"`
	Protocol    string `json:"protocol"`
	Info        string `json:"info"`
}

// TreeNode is one bounded node of the normalized protocol detail tree.
type TreeNode struct {
	Field    string     `json:"field"`
	Label    string     `json:"label"`
	Children []TreeNode `json:"children,omitempty"`
}

// PacketData is one normalized dissector record.
type PacketData struct {
	Number    uint64     `json:"number"`
	Timestamp string     `json:"timestamp"`
	Length    uint64     `json:"length"`
	Summary   Summary    `json:"summary"`
	Tree      []TreeNode `json:"tree"`
	Hex       string     `json:"hex"`
}

// StatusData reports running counters.
type StatusData struct {
	Captured  uint64 `json:"captured"`
	Displayed uint64 `json:"displayed"`
	Dropped   uint64 `json:"dropped"`
	Bytes     uint64 `json:"bytes"`
	State     string `json:"state"`
}

// EndData is the single terminal event of a clean stream.
type EndData struct {
	Reason    string `json:"reason"`
	Complete  bool   `json:"complete"`
	Captured  uint64 `json:"captured"`
	Displayed uint64 `json:"displayed"`
	Dropped   uint64 `json:"dropped"`
	Bytes     uint64 `json:"bytes"`
}

// ErrorData is a safe error when no clean end is possible.
type ErrorData struct {
	Code    string `json:"code"`
	Message string `json:"message"`
}

const (
	maxEKLine      = 2 << 20 // 2 MiB per dissector record
	maxTreeNodes   = 200
	maxTreeDepth   = 6
	maxStringRunes = 256
	maxHexRunes    = 4096
)

var (
	ErrEKTooLarge  = errors.New("dissector record is too large")
	ErrEKMalformed = errors.New("dissector record is malformed")
)

// ReadEK consumes TShark's EK output. It handles records fragmented across
// reads and several JSON values coalesced on one line, skips EK index records,
// and calls handle once per normalized packet. Line and tree growth are
// bounded; a malformed or oversized record aborts the analyzer with a safe
// error rather than growing memory without limit.
func ReadEK(reader io.Reader, handle func(PacketData) error) error {
	buffered := bufio.NewReaderSize(reader, 64<<10)
	var line []byte
	var seq uint64
	process := func(chunk []byte) error {
		if len(bytes.TrimSpace(chunk)) == 0 {
			return nil
		}
		decoder := json.NewDecoder(bytes.NewReader(chunk))
		for {
			var raw json.RawMessage
			if err := decoder.Decode(&raw); err != nil {
				if errors.Is(err, io.EOF) {
					return nil
				}
				return fmt.Errorf("%w: %v", ErrEKMalformed, err)
			}
			packet, ok, err := normalizeEKRecord(raw, seq+1)
			if err != nil {
				return err
			}
			if !ok {
				continue
			}
			seq++
			if err := handle(packet); err != nil {
				return err
			}
		}
	}
	for {
		chunk, err := buffered.ReadSlice('\n')
		line = append(line, chunk...)
		if len(line) > maxEKLine {
			return ErrEKTooLarge
		}
		if err == nil {
			if err := process(line); err != nil {
				return err
			}
			line = line[:0]
			continue
		}
		if errors.Is(err, io.EOF) {
			if len(line) > 0 {
				if err := process(line); err != nil {
					return err
				}
			}
			return nil
		}
		// bufio.ErrBufferFull: keep accumulating up to maxEKLine.
		if !errors.Is(err, bufio.ErrBufferFull) {
			return err
		}
	}
}

// normalizeEKRecord turns one EK object into a bounded packet record. It
// returns ok=false for index records and other non-packet metadata.
func normalizeEKRecord(raw json.RawMessage, seq uint64) (PacketData, bool, error) {
	var fields map[string]json.RawMessage
	if err := json.Unmarshal(raw, &fields); err != nil {
		return PacketData{}, false, fmt.Errorf("%w: %v", ErrEKMalformed, err)
	}
	layersRaw, ok := fields["layers"]
	if !ok {
		// EK index record: {"index":{...}} carries no packet data.
		return PacketData{}, false, nil
	}
	var layers map[string]json.RawMessage
	if err := json.Unmarshal(layersRaw, &layers); err != nil {
		return PacketData{}, false, fmt.Errorf("%w: %v", ErrEKMalformed, err)
	}

	packet := PacketData{
		Number:    seq,
		Timestamp: safeStringField(fields, "timestamp"),
		Tree:      []TreeNode{},
		Hex:       "",
	}
	if value, ok := layers["frame"]; ok {
		var frame map[string]json.RawMessage
		if err := json.Unmarshal(value, &frame); err == nil {
			if number, ok := scalarString(frame["frame.number"]); ok {
				if parsed, err := strconv.ParseUint(number, 10, 64); err == nil {
					packet.Number = parsed
				}
			}
			if length, ok := scalarString(frame["frame.len"]); ok {
				if parsed, err := strconv.ParseUint(length, 10, 64); err == nil {
					packet.Length = parsed
				}
			}
			if hexValue, ok := firstString(frame, "frame.hex", "frame.raw", "frame.frame_hex", "data.data"); ok {
				packet.Hex = safeHex(hexValue)
			}
		}
	}
	if packet.Timestamp == "" {
		if value, ok := layers["frame"]; ok {
			var frame map[string]json.RawMessage
			if json.Unmarshal(value, &frame) == nil {
				packet.Timestamp = safeStringField(frame, "frame.time")
			}
		}
	}

	budget := &treeBudget{nodes: maxTreeNodes}
	names := make([]string, 0, len(layers))
	for name := range layers {
		names = append(names, name)
	}
	sort.Strings(names)
	for _, name := range names {
		var children map[string]json.RawMessage
		if err := json.Unmarshal(layers[name], &children); err != nil {
			children = map[string]json.RawMessage{}
		}
		node, err := buildTreeNode(safeText(name), children, 1, budget)
		if err != nil {
			return PacketData{}, false, err
		}
		packet.Tree = append(packet.Tree, node)
	}

	packet.Summary = buildSummary(layers)
	return packet, true, nil
}

type treeBudget struct {
	nodes int
}

func buildTreeNode(field string, fields map[string]json.RawMessage, depth int, budget *treeBudget) (TreeNode, error) {
	node := TreeNode{Field: field, Label: ""}
	if budget.nodes <= 0 {
		return node, nil
	}
	budget.nodes--
	if label, ok := firstString(fields, "text", "description", "_description", "frame.info"); ok {
		node.Label = safeText(label)
	}
	if depth >= maxTreeDepth {
		return node, nil
	}
	keys := make([]string, 0, len(fields))
	for key := range fields {
		keys = append(keys, key)
	}
	sort.Strings(keys)
	for _, key := range keys {
		if budget.nodes <= 0 {
			break
		}
		value, ok := scalarString(fields[key])
		if !ok {
			continue
		}
		node.Children = append(node.Children, TreeNode{Field: safeText(key), Label: safeText(value)})
		budget.nodes--
	}
	return node, nil
}

func buildSummary(layers map[string]json.RawMessage) Summary {
	summary := Summary{}
	frame := objectOf(layers, "frame")
	for _, name := range []string{"ip", "ipv6", "arp", "eth"} {
		layer := objectOf(layers, name)
		if summary.Source == "" {
			summary.Source, _ = firstString(layer,
				"ip.src", "ipv6.src", "arp.src.proto_ipv4", "eth.src")
		}
		if summary.Destination == "" {
			summary.Destination, _ = firstString(layer,
				"ip.dst", "ipv6.dst", "arp.dst.proto_ipv4", "eth.dst")
		}
		if summary.Source != "" && summary.Destination != "" {
			break
		}
	}
	for _, name := range []string{"icmp", "icmpv6", "tcp", "udp", "arp", "ip", "ipv6", "eth"} {
		if _, ok := layers[name]; ok {
			summary.Protocol = safeText(name)
			break
		}
	}
	if info, ok := firstString(frame, "frame.info"); ok {
		summary.Info = safeText(info)
	}
	return summary
}

func objectOf(layers map[string]json.RawMessage, name string) map[string]json.RawMessage {
	raw, ok := layers[name]
	if !ok {
		return nil
	}
	result := map[string]json.RawMessage{}
	if err := json.Unmarshal(raw, &result); err != nil {
		return nil
	}
	return result
}

func scalarString(raw json.RawMessage) (string, bool) {
	if len(raw) == 0 {
		return "", false
	}
	var text string
	if err := json.Unmarshal(raw, &text); err == nil {
		return text, true
	}
	var number json.Number
	if err := json.Unmarshal(raw, &number); err == nil {
		return number.String(), true
	}
	var boolean bool
	if err := json.Unmarshal(raw, &boolean); err == nil {
		return strconv.FormatBool(boolean), true
	}
	return "", false
}

func firstString(fields map[string]json.RawMessage, names ...string) (string, bool) {
	for _, name := range names {
		if raw, ok := fields[name]; ok {
			if value, ok := scalarString(raw); ok {
				return value, true
			}
		}
	}
	return "", false
}

func safeStringField(fields map[string]json.RawMessage, name string) string {
	if raw, ok := fields[name]; ok {
		if value, ok := scalarString(raw); ok {
			return safeText(value)
		}
	}
	return ""
}

// safeText removes control characters and bounds string length. All TShark
// strings are rendered by the UI as text, never as markup; bounding them here
// also keeps an event inside the analyzer's memory budget.
func safeText(value string) string {
	var builder strings.Builder
	runes := 0
	for _, character := range value {
		if character < 0x20 || character == 0x7f || !utf8.ValidRune(character) {
			continue
		}
		if runes >= maxStringRunes {
			break
		}
		builder.WriteRune(character)
		runes++
	}
	return builder.String()
}

func safeHex(value string) string {
	var builder strings.Builder
	for _, character := range strings.ToLower(value) {
		if (character >= '0' && character <= '9') || (character >= 'a' && character <= 'f') ||
			character == ' ' || character == ':' {
			builder.WriteRune(character)
			if builder.Len() >= maxHexRunes {
				break
			}
		}
	}
	return strings.TrimSpace(builder.String())
}
