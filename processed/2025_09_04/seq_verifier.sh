#!/bin/bash

# Get all .done files in the current directory
files=(*.done)

# If no files found, exit
if [ ${#files[@]} -eq 0 ]; then
  echo "No .done files found."
  exit 1
fi

# Extract the 4th field (sequence number) from filenames
sequences=()
for f in "${files[@]}"; do
  seq=$(echo "$f" | awk -F. '{print $(NF-1)}')
  sequences+=("$seq")
done

# Sort and remove duplicates
sorted=($(printf "%s\n" "${sequences[@]}" | sort -n | uniq))

# Find min and max sequence
min=${sorted[0]}
max=${sorted[-1]}

echo "Found sequences from $min to $max"

# Check for missing numbers
missing=()
for ((i=min; i<=max; i++)); do
  if ! printf "%s\n" "${sorted[@]}" | grep -qx "$i"; then
    missing+=("$i")
  fi
done

if [ ${#missing[@]} -eq 0 ]; then
  echo "No missing sequences."
else
  echo "Missing sequences: ${missing[*]}"
fi
