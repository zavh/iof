#!/bin/bash

BASE_DIR="/home/billing/iofreport/backend/processed"

# Prompt for date input
read -p "Enter date (YYYY_MM_DD): " INPUT_DATE

# Validate format
if ! [[ "$INPUT_DATE" =~ ^[0-9]{4}_[0-9]{2}_[0-9]{2}$ ]]; then
    echo "Invalid format! Use YYYY_MM_DD."
    exit 1
fi

INPUT_DIR="$BASE_DIR/$INPUT_DATE"

# Check if input date directory exists
if [ ! -d "$INPUT_DIR" ]; then
    echo "Directory for $INPUT_DATE does not exist."
    exit 1
fi

# Convert input date to YYYY-MM-DD for date command
DATE_FMT=$(echo "$INPUT_DATE" | tr '_' '-')
PREV_DATE=$(date -d "$DATE_FMT -1 day" +"%Y_%m_%d")
PREV_DIR="$BASE_DIR/$PREV_DATE"

# Find previous day's max sequence
prev_max=0
if [ -d "$PREV_DIR" ]; then
    prev_max=$(ls "$PREV_DIR" 2>/dev/null | \
        grep -oE '[0-9]{6}\.done$' | \
        grep -oE '^[0-9]{6}' | \
        sort -n | tail -1)

    if [ -z "$prev_max" ]; then
        prev_max=0
    fi
fi

echo "Previous day's max sequence: $prev_max"

# Collect current day's sequences
current_seqs=$(ls "$INPUT_DIR" 2>/dev/null | \
    grep -oE '[0-9]{6}\.done$' | \
    grep -oE '^[0-9]{6}' | \
    sort -n)

if [ -z "$current_seqs" ]; then
    echo "No files found for $INPUT_DATE"
    exit 0
fi

# Convert to decimal (strip leading zeros for math)
cur_min=$(echo "$current_seqs" | head -1)
cur_max=$(echo "$current_seqs" | tail -1)

cur_min_dec=$((10#$cur_min))
cur_max_dec=$((10#$cur_max))
prev_max_dec=$((10#$prev_max))

echo "Input day's min sequence: $cur_min"
echo "Input day's max sequence: $cur_max"

expected_start=$((prev_max_dec + 1))

# Check if input day's min matches expected
if [ "$cur_min_dec" -ne "$expected_start" ]; then
    echo "⚠️ ERROR: Input day's min sequence ($cur_min) does not match expected ($(printf "%06d" $expected_start))"
fi

# Now check for missing numbers between cur_min and cur_max
missing=()
for ((seq=$cur_min_dec; seq<=$cur_max_dec; seq++)); do
    formatted=$(printf "%06d" $seq)
    if ! grep -q "^$formatted\$" <<< "$current_seqs"; then
        missing+=($formatted)
    fi
done

if [ ${#missing[@]} -eq 0 ]; then
    echo "✅ No missing sequences in $INPUT_DATE"
else
    echo "⚠️ Missing sequences in $INPUT_DATE:"
    printf "%s\n" "${missing[@]}"
fi

