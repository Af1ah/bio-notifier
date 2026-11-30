package main

import (
	"encoding/json"
	"fmt"
	"io"
	"os"
	"sort"
)

const maxIntervals = 8192

type interval struct {
	start int64
	end   int64
	index int
}

// Return endpoint indexes so PHP retains the original date objects.
func merge(input [][]int64) ([][2]int, error) {
	if len(input) > maxIntervals {
		return nil, fmt.Errorf("too many intervals")
	}
	ranges := make([]interval, 0, len(input))
	for i, pair := range input {
		if len(pair) != 2 {
			return nil, fmt.Errorf("invalid interval")
		}
		if pair[1] > pair[0] {
			ranges = append(ranges, interval{pair[0], pair[1], i})
		}
	}
	sort.SliceStable(ranges, func(i, j int) bool { return ranges[i].start < ranges[j].start })
	result := make([][2]int, 0, len(ranges))
	var end int64
	for _, span := range ranges {
		if len(result) == 0 || span.start > end {
			result = append(result, [2]int{span.index, span.index})
			end = span.end
		} else if span.end > end {
			result[len(result)-1][1] = span.index
			end = span.end
		}
	}
	return result, nil
}

func run(input io.Reader, output io.Writer) error {
	raw, err := io.ReadAll(io.LimitReader(input, 512*1024+1))
	if err != nil {
		return err
	}
	if len(raw) > 512*1024 {
		return fmt.Errorf("input too large")
	}
	var intervals [][]int64
	if err := json.Unmarshal(raw, &intervals); err != nil || intervals == nil {
		return fmt.Errorf("invalid interval list")
	}
	result, err := merge(intervals)
	if err != nil {
		return err
	}
	return json.NewEncoder(output).Encode(result)
}

func main() {
	if err := run(os.Stdin, os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
