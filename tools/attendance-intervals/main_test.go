package main

import (
	"reflect"
	"strings"
	"testing"
)

func TestMerge(t *testing.T) {
	// Manual intervals can overlap or touch device intervals. Keep the first
	// endpoint for ties and preserve gaps between completed sessions.
	input := [][]int64{{5, 10}, {1, 5}, {3, 4}, {14, 15}, {10, 12}, {14, 16}, {99, 99}, {12, 11}}
	want := [][2]int{{1, 4}, {3, 5}}
	got, err := merge(input)
	if err != nil || !reflect.DeepEqual(got, want) {
		t.Fatalf("merge = %v, %v; want %v", got, err, want)
	}
}

func TestInvalidInput(t *testing.T) {
	for _, input := range []string{"null", "[[1]]", "[[1,2,3]]", "[[1,2]] []", strings.Repeat(" ", 512*1024+1)} {
		if err := run(strings.NewReader(input), &strings.Builder{}); err == nil {
			t.Fatal("malformed input was accepted")
		}
	}
	if _, err := merge(make([][]int64, maxIntervals+1)); err == nil {
		t.Fatal("oversized list was accepted")
	}
}
