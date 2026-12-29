// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"path/filepath"
	"strings"
)

// canonicalImagePath resolves an attached host image path to the same absolute
// canonical form the API stores and compares (realpath semantics). A missing
// or unresolvable source still yields a cleaned absolute path for the response
// schema, but the caller marks the inventory incomplete and omits the version
// marker so deletion fails closed.
func canonicalImagePath(path string) (string, error) {
	absolute, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	resolved, err := filepath.EvalSymlinks(absolute)
	if err != nil {
		return filepath.Clean(absolute), err
	}
	if !filepath.IsAbs(resolved) {
		return "", errors.New("resolved image path is not absolute")
	}

	return filepath.Clean(resolved), nil
}

// nodeImageInventory returns every attached host image path for a node:
// primary image, ISO, kernel, initrd and template extra-disk image paths.
// Blank size_gb disks carry no path and are omitted. Docker registry images and
// VPCS nodes have no host image paths and return a non-nil empty list.
//
// A stopped node has no active runtime attachments: if any of its recorded
// paths is unavailable or cannot be resolved, report an empty complete list so
// an unrelated image deletion is not blocked by stale stopped state. Running
// nodes keep fail-closed completeness on unresolved paths.
func nodeImageInventory(spec Spec, state string) ([]string, bool) {
	images := make([]string, 0)
	complete := true
	switch spec.Engine {
	case "docker", "vpcs":
		return images, true
	}
	add := func(path string) {
		if strings.TrimSpace(path) == "" {
			return
		}
		canonical, err := canonicalImagePath(path)
		if err != nil {
			complete = false
			if canonical != "" {
				images = append(images, canonical)
			}
			return
		}
		images = append(images, canonical)
	}
	add(spec.Image)
	add(spec.ISO)
	add(spec.Kernel)
	add(spec.Initrd)
	for _, disk := range spec.Disks {
		if strings.TrimSpace(disk.Image) != "" {
			add(disk.Image)
		}
	}
	if state != "running" && !complete {
		return make([]string, 0), true
	}

	return images, complete
}
